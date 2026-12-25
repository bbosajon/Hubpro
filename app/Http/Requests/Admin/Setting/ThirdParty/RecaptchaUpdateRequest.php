<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty;

use App\Http\Requests\BaseRequest;
use App\Services\New\RecaptchaService;
use Illuminate\Validation\Rule;

class RecaptchaUpdateRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'status' => 'nullable|in:0,1',
            'site_key' => 'nullable|string|max:500',
            'secret_key' => 'nullable|string|max:500',
            'browser_probe_status' => ['nullable', Rule::in([RecaptchaService::BROWSER_PROBE_PASSED, RecaptchaService::BROWSER_PROBE_FAILED])],
            'browser_probe_token' => 'nullable|string|max:4000',
        ];
    }
}
