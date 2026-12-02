<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Đáp án hoặc dữ liệu dựng câu hỏi của giảng viên không chạy được khi chấm. Không so bài sinh viên với kết quả rỗng:
 * lượt chấm dừng lại.
 */
class ReferenceSolutionException extends HttpException
{
    public function __construct(string $reason, ?\Throwable $previous = null)
    {
        parent::__construct(422, "Không chạy được đáp án của câu hỏi nên chưa chấm được: {$reason}", $previous);
    }
}
