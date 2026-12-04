<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\AuthTokenService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AccountFixture;
use Tests\Concerns\UsesDefaultRolePermissions;
use Tests\TestCase;

/**
 * Đăng xuất thu hồi token, token nằm trong cookie HttpOnly, và request dùng cookie phải đến từ origin tin cậy.
 */
class AuthTokenCookieTest extends TestCase
{
    use DatabaseTransactions;
    use UsesDefaultRolePermissions;

    private const ORIGIN = 'https://isql.test';
    private const PASSWORD = 'secret123';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        config(['cors.allowed_origins' => [self::ORIGIN], 'app.url' => 'https://app.isql.test']);

        $this->user = User::create([
            'name'            => 'Cookie User',
            'email'           => 'cookie_' . uniqid() . '@gm.uit.edu.vn',
            'hashed_password' => Hash::make(self::PASSWORD),
            ...AccountFixture::for('student'),
            'status'          => 'Active',
            'initials'        => 'CU',
        ]);
    }

    private function login(): TestResponse
    {
        return $this->postJson('/api/auth/login', ['email' => $this->user->email, 'password' => self::PASSWORD])->assertOk();
    }

    /** Request mới như từ một trình duyệt khác: không giữ user đã xác thực của request trước. */
    private function fresh(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this;
    }

    private function withTokenCookie(string $token): static
    {
        // getJson()/postJson() chỉ gửi cookie khi bật withCredentials(), giống fetch(..., {credentials: "include"}).
        return $this->fresh()->withCredentials()->withUnencryptedCookie(AuthTokenService::COOKIE, $token);
    }

    private function tokenCount(): int
    {
        return DB::table('personal_access_tokens')->where('tokenable_id', $this->user->id)->count();
    }

    public function test_login_puts_the_token_in_an_http_only_cookie_and_not_in_the_body(): void
    {
        $res = $this->login()->assertJsonPath('user.id', $this->user->id)->assertJsonMissingPath('access_token');

        $cookie = $res->getCookie(AuthTokenService::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertNotEmpty($cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/api', $cookie->getPath());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertGreaterThan(time(), $cookie->getExpiresTime());
    }

    public function test_the_cookie_alone_authenticates_requests(): void
    {
        $token = $this->login()->authToken();

        $this->withTokenCookie($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('id', $this->user->id);
    }

    public function test_a_bearer_header_still_authenticates_requests(): void
    {
        $token = $this->login()->authToken();

        $this->fresh()->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('id', $this->user->id);
    }

    public function test_logout_revokes_the_token_and_clears_the_cookie(): void
    {
        $token = $this->login()->authToken();
        $this->assertSame(1, $this->tokenCount());

        $res = $this->withTokenCookie($token)->withHeader('Origin', self::ORIGIN)->postJson('/api/auth/logout')->assertNoContent();

        $cleared = $res->getCookie(AuthTokenService::COOKIE, false);
        $this->assertNotNull($cleared);
        $this->assertLessThan(time(), $cleared->getExpiresTime());
        $this->assertSame('/api', $cleared->getPath());
        $this->assertSame(0, $this->tokenCount());

        // Token cũ không còn dùng được, dù gửi bằng cookie hay header.
        $this->withTokenCookie($token)->getJson('/api/auth/me')->assertUnauthorized();
        $this->fresh()->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_logout_only_revokes_the_current_device(): void
    {
        $laptop = $this->login()->authToken();
        $phone = $this->fresh()->login()->authToken();

        $this->fresh()->withHeader('Authorization', "Bearer {$laptop}")->postJson('/api/auth/logout')->assertNoContent();

        $this->fresh()->withHeader('Authorization', "Bearer {$laptop}")->getJson('/api/auth/me')->assertUnauthorized();
        $this->fresh()->withHeader('Authorization', "Bearer {$phone}")->getJson('/api/auth/me')->assertOk();
    }

    public function test_logout_without_a_valid_token_still_clears_the_cookie(): void
    {
        $this->fresh()->postJson('/api/auth/logout')->assertNoContent()
            ->assertCookieExpired(AuthTokenService::COOKIE);

        $this->withTokenCookie('999|not-a-real-token')->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/auth/logout')->assertNoContent();
    }

    public function test_logout_all_revokes_every_token_of_the_account(): void
    {
        $first = $this->login()->authToken();
        $this->fresh()->login();
        $this->fresh()->login();
        $this->assertSame(3, $this->tokenCount());

        $this->fresh()->withHeader('Authorization', "Bearer {$first}")
            ->postJson('/api/auth/logout-all')->assertOk()->assertJsonPath('revoked', 3);

        $this->assertSame(0, $this->tokenCount());
    }

    public function test_logout_all_needs_authentication(): void
    {
        $this->fresh()->postJson('/api/auth/logout-all')->assertUnauthorized();
    }

    public function test_a_cookie_request_that_changes_data_from_a_foreign_origin_is_rejected(): void
    {
        $token = $this->login()->authToken();

        $this->withTokenCookie($token)->withHeader('Origin', 'https://evil.example')
            ->postJson('/api/auth/logout')->assertForbidden();
        $this->assertSame(1, $this->tokenCount());

        // Không có Origin lẫn Referer: không xác định được nguồn nên cũng bị chặn.
        $this->withTokenCookie($token)->patchJson('/api/auth/me', ['name' => 'Hacked'])->assertForbidden();
        $this->assertSame('Cookie User', $this->user->fresh()->name);
    }

    public function test_a_trusted_referer_is_accepted_when_origin_is_missing(): void
    {
        $token = $this->login()->authToken();

        $this->withTokenCookie($token)->withHeader('Referer', self::ORIGIN . '/profile')
            ->patchJson('/api/auth/me', ['name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $this->user->fresh()->name);
    }

    public function test_app_url_counts_as_a_trusted_origin(): void
    {
        $token = $this->login()->authToken();

        $this->withTokenCookie($token)->withHeader('Origin', 'https://app.isql.test')
            ->postJson('/api/auth/logout')->assertNoContent();
        $this->assertSame(0, $this->tokenCount());
    }

    public function test_safe_requests_with_the_cookie_are_allowed_from_any_origin(): void
    {
        $token = $this->login()->authToken();

        $this->withTokenCookie($token)->withHeader('Origin', 'https://evil.example')
            ->getJson('/api/auth/me')->assertOk();
    }

    public function test_bearer_requests_are_not_subject_to_the_origin_check(): void
    {
        $token = $this->login()->authToken();

        $this->fresh()->withHeader('Authorization', "Bearer {$token}")->withHeader('Origin', 'https://evil.example')
            ->postJson('/api/auth/logout')->assertNoContent();
        $this->assertSame(0, $this->tokenCount());
    }

    public function test_tokens_expire_after_the_configured_lifetime(): void
    {
        config(['sanctum.expiration' => 60]);
        $token = $this->login()->authToken();

        $this->assertSame(60, (int) round(($this->login()->getCookie(AuthTokenService::COOKIE, false)->getExpiresTime() - time()) / 60));

        DB::table('personal_access_tokens')->where('tokenable_id', $this->user->id)->update(['created_at' => now()->subMinutes(61)]);

        $this->fresh()->withHeader('Authorization', "Bearer {$token}")->getJson('/api/auth/me')->assertUnauthorized();
    }
}
