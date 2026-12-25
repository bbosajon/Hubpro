<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;

class EnvironmentUpdateRequest extends BaseRequest
{
    public const DEBUG_VALUES = ['true', 'false'];

    public const MODE_VALUES = ['live', 'dev'];

    public function rules(): array
    {
        return [
            'app_debug' => ['nullable', 'string', 'in:'.implode(',', self::DEBUG_VALUES)],
            'app_mode' => ['nullable', 'string', 'in:'.implode(',', self::MODE_VALUES)],
        ];
    }

    public function messages(): array
    {
        return [
            'app_debug.string' => translate('Please choose whether debug mode is on or off.'),
            'app_debug.in' => translate('Please choose whether debug mode is on or off.'),
            'app_mode.string' => translate('Please choose the app mode from the list.'),
            'app_mode.in' => translate('Please choose the app mode from the list.'),
        ];
    }
}
