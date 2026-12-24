<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Models\BranchPause;
use App\Services\StoreApp\BranchPauseService;
use Illuminate\Validation\Rule;

/** WAFFRLI Store Application (2026-12-26, phase 6) — minutes omitted = until somebody resumes. */
class StorePauseRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::in(BranchPause::REASONS)],
            'note' => ['nullable', 'required_if:reason,other', 'string', 'max:255'],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:'.BranchPauseService::MAX_MINUTES],
        ];
    }
}
