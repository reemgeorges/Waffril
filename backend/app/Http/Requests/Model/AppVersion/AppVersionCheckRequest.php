<?php

namespace App\Http\Requests\Model\AppVersion;

use App\Http\Requests\Basic\BasicRequest;
use App\Models\AppVersion;
use App\Support\AppVersion\SemanticVersion;

/** WAFFRLI (2026-12-20) — GET …/app-version?platform=android&version=1.4.2&build=42 */
class AppVersionCheckRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'platform' => ['required', 'string', 'in:'.implode(',', AppVersion::PLATFORMS)],
            'version' => ['required', 'string', 'max:32', function (string $attribute, $value, \Closure $fail) {
                if (! SemanticVersion::isValid((string) $value)) {
                    $fail(__('messages.app_version.invalid_version'));
                }
            }],
            'build' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ];
    }
}
