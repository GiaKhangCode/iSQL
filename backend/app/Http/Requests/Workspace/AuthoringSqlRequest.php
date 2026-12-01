<?php

namespace App\Http\Requests\Workspace;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Chạy thử đáp án khi soạn nội dung: POST /api/problems/validate và /validate-stage.
 *
 * Controller chỉ chuyển validated() xuống service nên key không khai báo ở đây bị bỏ (kể cả key con của question).
 */
class AuthoringSqlRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'part'               => 'sometimes|nullable|string|max:20',
            'database'           => 'sometimes|nullable|string|max:50',
            'schema'             => 'sometimes|nullable|string',
            'schema_sql'         => 'sometimes|nullable|string',
            'seedData'           => 'sometimes|nullable|string',
            'seed_data'          => 'sometimes|nullable|string',
            'setupSql'           => 'sometimes|nullable|string',
            'setup_sql'          => 'sometimes|nullable|string',
            'referenceSolution'  => 'sometimes|nullable|string',
            'reference_solution' => 'sometimes|nullable|string',
            'prepareOnly'        => 'sometimes|nullable|boolean',
            'prepare_only'       => 'sometimes|nullable|boolean',
            'question'            => 'sometimes|nullable|array',
            'question.id'         => 'sometimes|nullable|string|max:100',
            'question.answer'     => 'sometimes|nullable|string',
            'question.startFrom'  => 'sometimes|nullable|string|max:20',
            'question.start_from' => 'sometimes|nullable|string|max:20',
            'question.setupDdl'   => 'sometimes|nullable|string',
            'question.setup_ddl'  => 'sometimes|nullable|string',
            'question.setupDml'   => 'sometimes|nullable|string',
            'question.setup_dml'  => 'sometimes|nullable|string',
            'question.probes'     => 'sometimes|nullable|array',
            'question.probes.*'   => 'nullable|string',
        ];
    }
}
