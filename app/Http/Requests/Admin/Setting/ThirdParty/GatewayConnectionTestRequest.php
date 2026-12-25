<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty;

use App\Http\Requests\BaseRequest;

abstract class GatewayConnectionTestRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    /** @return array<string, array<int, string>> */
    abstract protected function credentialFieldMap(): array;

    /** @return array<string, string> */
    public function credentials(): array
    {
        $credentials = [];

        foreach ($this->credentialFields() as $field) {
            $credentials[$field] = trim((string) $this->input($field));
        }

        return $credentials;
    }

    /** @return array<string, string> */
    protected function credentialRules(): array
    {
        $rules = [];

        foreach ($this->credentialFields() as $field) {
            $rules[$field] = 'required|string|max:500';
        }

        return $rules;
    }

    /** @return array<string, string> */
    protected function credentialMessages(): array
    {
        return [
            'required' => translate('Fill in every credential field to test the connection'),
            'string' => translate('Every credential field must be text'),
            'max' => translate('A credential field may not be longer than 500 characters'),
        ];
    }

    /** @return array<int, string> */
    private function credentialFields(): array
    {
        return $this->credentialFieldMap()[(string) $this->input('gateway')] ?? [];
    }
}
