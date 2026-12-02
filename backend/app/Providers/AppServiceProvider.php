<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: bộ nhớ đệm quyền sống trong một request/job, không rò sang request sau (queue worker).
        $this->app->scoped(\App\Services\Access\AccessControlService::class);

        // Kết nối sandbox SQL Server luôn có thời gian chờ truy vấn và chờ khóa.
        $this->app->bind('db.connector.sqlsrv', \App\Database\SandboxSqlServerConnector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Chặn dò mật khẩu: tối đa 10 lần/phút cho mỗi (tên đăng nhập, IP). Tính theo từng tên nên cả phòng thi
        // dùng chung một IP vẫn không ảnh hưởng nhau.
        RateLimiter::for('login', function (Request $request) {
            $account = Str::lower(trim((string) ($request->input('username') ?? $request->input('email') ?? '')));

            return Limit::perMinute(10)
                ->by($account . '|' . $request->ip())
                ->response(fn () => response()->json([
                    'message' => 'Too Many Attempts.',
                    'detail'  => 'Bạn đăng nhập sai quá nhiều lần. Vui lòng thử lại sau ít phút.',
                ], 429));
        });

        // Quên mật khẩu: giới hạn theo email để không dò được mã và không dội thư vào hộp thư người khác;
        // thêm trần theo IP (đủ rộng cho cả phòng máy dùng chung một IP) để không quét hàng loạt email.
        $otpLimits = fn (int $perEmail, int $perIp) => function (Request $request) use ($perEmail, $perIp) {
            $email = Str::lower(trim((string) $request->input('email')));
            $tooMany = fn () => response()->json([
                'message' => 'Too Many Attempts.',
                'detail'  => 'Bạn thao tác quá nhiều lần. Vui lòng thử lại sau ít phút.',
            ], 429);

            return [
                Limit::perMinutes(15, $perEmail)->by('email|' . $email)->response($tooMany),
                Limit::perMinutes(15, $perIp)->by('ip|' . $request->ip())->response($tooMany),
            ];
        };

        RateLimiter::for('otp-send', $otpLimits(3, 60));
        RateLimiter::for('otp-check', $otpLimits(10, 200));

        // Chạy SQL: giới hạn theo từng người dùng (không theo IP, để cả lớp dùng chung IP không chặn nhau).
        foreach (['sandbox-run' => 60, 'sandbox-read' => 120, 'sandbox-author' => 200] as $name => $perMinute) {
            RateLimiter::for($name, fn (Request $request) => Limit::perMinute($perMinute)
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip()))
                ->response(fn () => response()->json([
                    'message' => 'Too Many Attempts.',
                    'detail'  => 'Bạn chạy quá nhiều lần trong một phút. Vui lòng chờ một chút rồi thử lại.',
                ], 429)));
        }
    }
}
