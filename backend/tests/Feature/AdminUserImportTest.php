<?php

namespace Tests\Feature;

use App\Jobs\ImportUsersJob;
use App\Models\AccessRole;
use App\Models\User;
use App\Services\UserImportService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\UsesDefaultRolePermissions;
use Tests\TestCase;

/**
 * POST /api/admin/users/import: kiểm tra file ngay, tạo tài khoản trên hàng đợi `imports` theo từng phần,
 * GET /api/admin/users/import/{id} trả tiến độ theo đúng các trường giao diện đọc.
 */
class AdminUserImportTest extends TestCase
{
    use DatabaseTransactions;
    use UsesDefaultRolePermissions;

    private string $tag;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->tag = 'imp' . random_int(100000000, 999999999);

        $this->admin = $this->makeManager('a');
        Sanctum::actingAs($this->admin);
    }

    /** Tài khoản chỉ có user.manage (không có access.manage). */
    private function makeManager(string $suffix): User
    {
        $user = User::create([
            'email' => "mgr{$suffix}_{$this->tag}@x.vn", 'hashed_password' => 'x', 'name' => 'Quản lý', 'initials' => 'QL',
            'account_type' => 'staff', 'status' => 'Active',
        ]);
        $role = AccessRole::create(['name' => "Role {$suffix} {$this->tag}"]);
        $role->syncPermissions(['user.manage']);
        $user->accessRoles()->attach($role->id);

        return $user;
    }

    private function csv(array $lines): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('users.csv', implode("\n", $lines) . "\n");
    }

    /** @return list<string> */
    private function rows(int $count, string $role = ''): array
    {
        $lines = ['name,email,account_type,role,password'];
        for ($i = 1; $i <= $count; $i++) {
            $lines[] = "User {$i},u{$i}_{$this->tag}@uit.edu.vn,student,{$role},secret{$i}pass";
        }

        return $lines;
    }

    private function import(array $lines)
    {
        return $this->post('/api/admin/users/import', ['file' => $this->csv($lines)], ['Accept' => 'application/json']);
    }

    public function test_import_creates_accounts_and_reports_the_fields_the_ui_reads(): void
    {
        $response = $this->import($this->rows(3))->assertStatus(202);

        // Hàng đợi sync trong test: job đã chạy xong khi request trả về.
        $id = $response->json('id');
        $status = $this->getJson("/api/admin/users/import/{$id}")->assertOk()->json();
        $this->assertSame('done', $status['status']);
        $this->assertSame(3, $status['total_processed']);
        $this->assertSame(3, $status['success_count']);
        $this->assertSame(0, $status['failed_count']);
        $this->assertSame([], $status['errors']);
        $this->assertArrayNotHasKey('actor_id', $status);

        $user = User::where('email', "u2_{$this->tag}@uit.edu.vn")->firstOrFail();
        $this->assertTrue(Hash::check('secret2pass', $user->hashed_password));
        $this->assertSame('student', $user->account_type);
    }

    public function test_rows_are_hashed_in_chunks_on_the_imports_queue_with_an_encrypted_payload(): void
    {
        Queue::fake();
        $count = UserImportService::CHUNK * 2 + 3;
        $id = $this->import($this->rows($count))->assertStatus(202)->assertJsonPath('status', 'queued')->json('id');

        $this->assertTrue(is_subclass_of(ImportUsersJob::class, ShouldBeEncrypted::class));
        Queue::assertPushedOn('imports', ImportUsersJob::class);

        // Chạy lần lượt từng phần như worker: mỗi phần băm CHUNK dòng rồi đặt job cho phần kế tiếp.
        $steps = 0;
        while (($job = Queue::pushed(ImportUsersJob::class)->last()) && $steps < 10) {
            $before = Queue::pushed(ImportUsersJob::class)->count();
            $job->handle(app(UserImportService::class));
            $steps++;
            if (Queue::pushed(ImportUsersJob::class)->count() === $before) {
                break;
            }
            $this->assertSame(
                min($count, UserImportService::CHUNK * $steps),
                $this->getJson("/api/admin/users/import/{$id}")->json('hashed_count')
            );
        }

        $this->assertSame(3, $steps);
        $this->getJson("/api/admin/users/import/{$id}")->assertJsonPath('status', 'done')->assertJsonPath('success_count', $count);
        $this->assertSame($count, User::where('email', 'like', "%_{$this->tag}@uit.edu.vn")->count());
    }

    public function test_unknown_role_is_reported_with_its_row_number(): void
    {
        $lines = $this->rows(2);
        $lines[2] = "User 2,u2_{$this->tag}@uit.edu.vn,student,khong-co-vai-tro,secret2pass";

        $this->import($lines)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['row_3'])
            ->assertJsonMissingValidationErrors(['row_2', 'role_id']);
        $this->assertSame(0, User::where('email', 'like', "%_{$this->tag}@uit.edu.vn")->count());
    }

    public function test_role_the_importer_may_not_grant_is_reported_with_its_row_number(): void
    {
        $sensitive = AccessRole::create(['name' => "Sensitive {$this->tag}"]);
        $sensitive->syncPermissions(['access.manage']);

        $this->import($this->rows(1, $sensitive->name))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['row_2']);
    }

    public function test_email_taken_after_validation_fails_the_whole_import(): void
    {
        Queue::fake();
        $id = $this->import($this->rows(2))->assertStatus(202)->json('id');

        User::create([
            'email' => "u2_{$this->tag}@uit.edu.vn", 'hashed_password' => 'x', 'name' => 'Đã có', 'initials' => 'DC',
            'account_type' => 'student', 'status' => 'Active',
        ]);
        Queue::pushed(ImportUsersJob::class)->last()->handle(app(UserImportService::class));

        $status = $this->getJson("/api/admin/users/import/{$id}")->assertOk()->json();
        $this->assertSame('failed', $status['status']);
        $this->assertSame(0, $status['success_count']);
        $this->assertNotEmpty($status['message']);
        $this->assertFalse(User::where('email', "u1_{$this->tag}@uit.edu.vn")->exists());
    }

    public function test_status_is_visible_only_to_the_importer(): void
    {
        $id = $this->import($this->rows(1))->assertStatus(202)->json('id');

        Sanctum::actingAs($this->makeManager('b'));
        $this->getJson("/api/admin/users/import/{$id}")->assertNotFound();
        $this->getJson('/api/admin/users/import/khong-ton-tai')->assertNotFound();
    }
}
