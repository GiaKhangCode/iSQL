<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sandbox không chạy được vì lý do không thuộc bài làm (đang bận, đụng khóa, mất kết nối). Không bao giờ được tính là
 * bài sai: API trả 503, job chấm bài thử lại.
 */
class SandboxUnavailableException extends HttpException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(503, 'Hệ thống đang bận chạy SQL, vui lòng thử lại sau ít giây.', $previous);
    }
}
