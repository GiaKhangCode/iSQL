<?php

namespace App\Services\SqlServer;

use App\Exceptions\ReferenceSolutionException;
use App\Exceptions\SandboxUnavailableException;
use PDOException;
use Throwable;

/** Phân biệt lỗi của hạ tầng sandbox với lỗi của SQL được chạy. */
final class SandboxFailure
{
    /** Deadlock, hết thời gian chờ khóa, không lấy được khóa tạo sandbox. */
    private const NATIVE_CODES = [1205, 1222, 50002];

    public static function isInfrastructure(Throwable $e): bool
    {
        if ($e instanceof SandboxUnavailableException) {
            return true;
        }
        if (!$e instanceof PDOException) {
            return false;
        }
        // Dựa vào mã lỗi của driver, không dựa vào nội dung: script của sinh viên tự ném được thông báo bất kỳ.
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array((int) ($e->errorInfo[1] ?? 0), self::NATIVE_CODES, true)
            || str_starts_with($state, '08')
            || ($state === 'HYT00' && str_contains($e->getMessage(), 'Login timeout'))
            || (int) ($e->errorInfo[1] ?? 0) === 4060;
    }

    /** Đặt ở đầu các khối catch biến lỗi thành "kết quả bài làm": lỗi không thuộc bài làm phải đi tiếp lên trên. */
    public static function rethrow(Throwable $e): void
    {
        if ($e instanceof ReferenceSolutionException || self::isInfrastructure($e)) {
            throw $e;
        }
    }
}
