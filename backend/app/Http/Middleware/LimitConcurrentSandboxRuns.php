<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mỗi người dùng chỉ được chạy SQL cùng lúc tối đa {@see self::SLOTS} request, để một người gửi nhiều lệnh chậm không
 * chiếm hết tiến trình PHP của người khác.
 */
class LimitConcurrentSandboxRuns
{
    private const SLOTS = 2;
    /** Giây giữ chỗ tối đa; chỉ hết hạn khi tiến trình chết giữa chừng. */
    private const LOCK_SECONDS = 180;

    public function handle(Request $request, Closure $next): Response
    {
        $userId = $request->user()?->getAuthIdentifier();
        if ($userId === null) {
            return $next($request);
        }

        for ($slot = 0; $slot < self::SLOTS; $slot++) {
            $lock = Cache::lock("sandbox-user:{$userId}:{$slot}", self::LOCK_SECONDS);
            if ($lock->get()) {
                try {
                    return $next($request);
                } finally {
                    $lock->release();
                }
            }
        }

        return response()->json([
            'message' => 'Too Many Attempts.',
            'detail'  => 'Bạn đang có lệnh SQL chạy dở. Vui lòng chờ lệnh đó xong rồi thử lại.',
        ], 429);
    }
}
