<?php

namespace App\Services\SqlServer;

use App\Exceptions\SandboxUnavailableException;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Khóa chung của sandbox: mỗi lúc chỉ một lượt (trên mọi tiến trình PHP và worker) làm việc với database sandbox.
 *
 * Mọi schema nằm chung một database, và lệnh tạo/xóa bảng của lượt này khóa danh mục hệ thống khiến lượt khác đọc cấu
 * trúc bảng bị hết thời gian chờ khóa hoặc deadlock, dẫn tới chấm sai. Gọi lồng nhau trong cùng tiến trình thì dùng
 * lại khóa đang giữ.
 */
final class SandboxLock
{
    private const NAME = 'sandbox-exclusive';
    /** Giây giữ khóa tối đa; chỉ hết hạn khi tiến trình chết giữa chừng. Dài hơn một lượt chạy kể cả dọn dẹp. */
    private const HOLD_SECONDS = 180;

    private static bool $held = false;

    /**
     * @template T
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        if (self::$held) {
            return $work();
        }

        $lock = Cache::lock(self::NAME, self::HOLD_SECONDS);
        $deadline = microtime(true) + (int) config('database.connections.sqlsrv.lock_wait', 20);
        while (!$lock->get()) {
            if (microtime(true) >= $deadline) {
                throw new SandboxUnavailableException();
            }
            usleep(50_000);
        }

        self::$held = true;
        try {
            return $work();
        } finally {
            self::$held = false;
            $lock->release();
            // Worker chấm bài chạy nhiều lượt liên tiếp: nghỉ một nhịp để lượt "Chạy" của người đang chờ chen vào được.
            $yield = (int) config('database.connections.sqlsrv.lock_yield_ms', 0);
            if ($yield > 0) {
                usleep($yield * 1000);
            }
        }
    }
}
