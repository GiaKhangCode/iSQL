<?php

namespace App\Http\Requests\Workspace;

/** POST /api/problems/{id}/run và /submit: như workspace nhưng bắt buộc có câu truy vấn. */
class PracticeQueryRequest extends WorkspaceRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'query' => 'required|string|max:' . self::MAX_SCRIPT];
    }
}
