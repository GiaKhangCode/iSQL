<?php

namespace Tests\Feature;

use App\Models\AccessRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesDefaultRolePermissions;
use Tests\TestCase;

/**
 * Đặc tả GET /api/admin/users (phân trang, lọc, tìm) và GET /api/admin/users/export.
 * Dev DB có sẵn dữ liệu nên mọi tài khoản của test mang một nhãn riêng để tìm đúng.
 */
class AdminUserListTest extends TestCase
{
    use DatabaseTransactions;
    use UsesDefaultRolePermissions;

    private string $tag;
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        // Chỉ chữ số: nhãn nằm trong email nên không được chứa các từ đem đi tìm ("do", "an"...).
        $this->tag = 'ul' . random_int(100000000, 999999999);

        $names = [1 => 'Đỗ Văn An', 2 => 'Trần Thị Bình', 3 => 'Lê Văn Cường', 4 => 'Phạm "Dũng", Jr', 5 => 'Võ Thị Em'];
        foreach ($names as $i => $name) {
            $this->users[$i] = User::create([
                'email'           => "{$this->tag}{$i}@uit.edu.vn",
                'hashed_password' => 'x',
                'name'            => $name,
                'initials'        => 'US',
                'account_type'    => $i === 3 ? 'staff' : 'student',
                'status'          => $i === 2 ? 'Inactive' : 'Active',
            ]);
            $this->users[$i]->forceFill(['created_at' => "2026-03-0{$i} 10:00:00"])->save();
        }

        $admin = User::create([
            'email' => 'admin_' . $this->tag . '@x.vn', 'hashed_password' => 'x', 'name' => 'Quản trị', 'initials' => 'QT',
            'account_type' => 'staff', 'status' => 'Active',
        ]);
        $role = AccessRole::create(['name' => 'Role ' . $this->tag]);
        $role->syncPermissions(['user.manage']);
        $admin->accessRoles()->attach($role->id);
        Sanctum::actingAs($admin);
    }

    private function page(string $query = ''): array
    {
        return $this->getJson("/api/admin/users?search={$this->tag}{$query}")->assertOk()->json();
    }

    private function expect(array $numbers, array $page): void
    {
        $this->assertSame(
            array_map(fn ($i) => $this->users[$i]->email, $numbers),
            array_column($page['data'], 'email')
        );
    }

    public function test_pages_by_creation_date_in_both_directions_and_finds_an_account(): void
    {
        // Tài khoản quản trị của test cũng mang nhãn trong email; lọc theo ngày để chỉ còn 5 tài khoản.
        $range = '&date_from=2026-03-01&date_to=2026-03-05';

        $second = $this->page("{$range}&per_page=2&page=2");
        $this->expect([3, 2], $second);
        $this->assertSame([5, 2, 2], [$second['total'], $second['page'], $second['perPage']]);
        $this->expect([1, 2], $this->page("{$range}&per_page=2&order=asc"));
        $this->assertSame(3, $this->page("{$range}&per_page=2&focus={$this->users[1]->email}")['page']);
        $this->assertSame(3, $this->page("{$range}&per_page=2&page=50")['page']);
    }

    public function test_filters_and_accent_insensitive_search(): void
    {
        $this->expect([2], $this->page('&status=Inactive'));
        $this->expect([3], $this->page('&account_type=staff&date_to=2026-03-05'));
        // "do" khớp "Đỗ"; mọi từ đều phải khớp, ở bất kỳ cột nào.
        $this->expect([1], $this->page('%20do%20AN'));
        $this->expect([], $this->page('%20do%20binh'));
        $this->expect([], $this->page('%20%25'));

        $studentRole = (string) AccessRole::where('slug', 'student')->value('id');
        $this->expect([5, 4, 2, 1], $this->page("&role={$studentRole}"));
        $this->getJson('/api/admin/users?status=Khac')->assertStatus(422);
    }

    public function test_export_returns_every_account_as_escaped_csv(): void
    {
        $response = $this->get('/api/admin/users/export')->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));

        $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($response->getContent())));
        $this->assertSame(['Name', 'Email', 'Account type', 'Roles', 'Status'], $rows[0]);
        $this->assertCount(User::count() + 1, $rows);
        $mine = collect($rows)->firstWhere(1, $this->users[4]->email);
        $this->assertSame('Phạm "Dũng", Jr', $mine[0]);
    }
}
