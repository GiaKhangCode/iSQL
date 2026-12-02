<?php

namespace App\Http\Requests\Workspace;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Dữ liệu người làm bài được gửi khi chạy, xem hoặc nộp bài trong workspace (/api/problems/{id}/...).
 *
 * Controller chỉ chuyển validated() xuống service nên key không khai báo ở đây bị bỏ. Quyền được vào bài toán và
 * hoạt động do ProblemService kiểm tra.
 */
class WorkspaceRequest extends FormRequest
{
    /** Ký tự tối đa của một script bài làm. */
    public const MAX_SCRIPT = 100_000;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'part'        => 'sometimes|nullable|string|max:20',
            'source'      => 'sometimes|nullable|string|max:50',
            'context'     => 'sometimes|nullable|string|max:50',
            'database'    => 'sometimes|nullable|string|max:50',
            'solutionId'  => 'sometimes|nullable|string|max:100',
            'solution_id' => 'sometimes|nullable|string|max:100',
            'questionId'  => 'sometimes|nullable|string|max:100',
            'question_id' => 'sometimes|nullable|string|max:100',
            'query'       => 'sometimes|nullable|string|max:' . self::MAX_SCRIPT,
            'script'      => 'sometimes|nullable|string|max:' . self::MAX_SCRIPT,
            'ddl'         => 'sometimes|nullable|string|max:' . self::MAX_SCRIPT,
            'dml'         => 'sometimes|nullable|string|max:' . self::MAX_SCRIPT,
            'trigger'     => 'sometimes|nullable|string|max:' . self::MAX_SCRIPT,
        ];
    }
}
