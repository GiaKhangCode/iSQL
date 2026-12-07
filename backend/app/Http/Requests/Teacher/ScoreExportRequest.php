<?php

namespace App\Http\Requests\Teacher;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validate xuất bảng điểm (GET /api/teacher/statistics/scores?class_id=...&activity_ids[]=...).
 * Quyền statistics.view được chặn ở route; lớp có thuộc phạm vi giảng viên hay không do ScoreExportService kiểm tra.
 */
class ScoreExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'class_id'       => ['required', 'string', 'max:100'],
            'activity_ids'   => ['required', 'array', 'min:1', 'max:200'],
            'activity_ids.*' => ['required', 'string', 'distinct', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'class_id.required'     => 'Chọn một lớp.',
            'activity_ids.required' => 'Chọn ít nhất một bài tập.',
            'activity_ids.min'      => 'Chọn ít nhất một bài tập.',
        ];
    }
}
