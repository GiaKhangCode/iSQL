<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordOtpMail;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\AccountFixture;
use Tests\TestCase;

/** Cách lưu mã đặt lại mật khẩu: một mã mỗi email, log không lộ dữ liệu, mã hết hạn được dọn. */
class PasswordResetOtpStorageTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(): string
    {
        $email = 'otp_' . uniqid() . '@uit.edu.vn';
        User::create([
            'name'            => 'Otp User',
            'email'           => $email,
            'hashed_password' => Hash::make('old_pass_123'),
            ...AccountFixture::for('student'),
            'status'          => 'Active',
            'initials'        => 'OU',
        ]);

        return $email;
    }

    /** @return list<string> mã trong các thư đã gửi tới $email, theo thứ tự gửi */
    private function sentCodes(string $email): array
    {
        return Mail::sent(ResetPasswordOtpMail::class, fn ($mail) => $mail->hasTo($email))
            ->map(fn (ResetPasswordOtpMail $mail) => $mail->otp)
            ->values()
            ->all();
    }

    public function test_requesting_again_replaces_the_code_and_resets_attempts(): void
    {
        Mail::fake();
        $email = $this->makeUser();

        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();
        $this->postJson('/api/auth/verify-otp', ['email' => $email, 'otp' => '000000'])->assertStatus(400);
        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertOk();

        $rows = DB::table('password_reset_tokens')->where('email', $email)->get();
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]->attempts);

        // Trong test, việc chạy sau response bị lặp lại ở mỗi request nên thư cũ có thể xuất hiện nhiều lần:
        // mã cũ là thư đầu tiên, mã mới là thư cuối cùng.
        $codes = $this->sentCodes($email);
        $old = $codes[0];
        $new = end($codes);
        if ($old !== $new) {
            $this->postJson('/api/auth/verify-otp', ['email' => $email, 'otp' => $old])->assertStatus(400);
        }
        $this->postJson('/api/auth/verify-otp', ['email' => $email, 'otp' => $new])->assertOk();
    }

    public function test_email_is_unique_in_the_code_table(): void
    {
        $row = ['email' => 'dup_' . uniqid() . '@uit.edu.vn', 'token' => 'x', 'attempts' => 0,
            'created_at' => now(), 'expires_at' => now()->addMinutes(15)];
        DB::table('password_reset_tokens')->insert($row);

        $this->expectException(QueryException::class);
        DB::table('password_reset_tokens')->insert($row);
    }

    public function test_database_error_logs_only_the_error_code(): void
    {
        $email = 'leak_' . uniqid() . '@uit.edu.vn';
        $hash = Hash::make('123456');
        $pdo = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
        $pdo->errorInfo = ['40001', 1213, 'Deadlock found'];
        $failure = new QueryException('mysql', 'insert into `password_reset_tokens` values (?, ?)', [$email, $hash], $pdo);

        $this->mock(UserService::class)->shouldReceive('sendPasswordResetOtp')->andThrow($failure);
        Log::shouldReceive('error')->once()->withArgs(function (string $message) use ($email, $hash) {
            return str_contains($message, 'SQLSTATE')
                && !str_contains($message, $email)
                && !str_contains($message, $hash)
                && !str_contains($message, 'insert into');
        });

        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertStatus(500);
    }

    public function test_prune_command_removes_only_expired_codes(): void
    {
        $expired = 'old_' . uniqid() . '@uit.edu.vn';
        $live = 'new_' . uniqid() . '@uit.edu.vn';
        DB::table('password_reset_tokens')->insert([
            ['email' => $expired, 'token' => 'x', 'attempts' => 0, 'created_at' => Carbon::now()->subHour(), 'expires_at' => Carbon::now()->subMinutes(45)],
            ['email' => $live, 'token' => 'x', 'attempts' => 0, 'created_at' => Carbon::now(), 'expires_at' => Carbon::now()->addMinutes(15)],
        ]);

        $this->artisan('auth:prune-reset-codes')->assertSuccessful();

        $this->assertFalse(DB::table('password_reset_tokens')->where('email', $expired)->exists());
        $this->assertTrue(DB::table('password_reset_tokens')->where('email', $live)->exists());
    }
}
