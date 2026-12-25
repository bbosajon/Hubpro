<?php

namespace App\Http\Requests\Admin\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use Illuminate\Validation\Rule;

class DeliverymanFilterRequest extends FilterRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'business_module' => ['nullable', Rule::in(array_merge([AnalyticsPeriod::ALL_MODULES], $this->allowedModules()))],
        ]);
    }

    public function excludedModules(): array
    {
        return [BusinessModule::AUCTION];
    }

    private function allowedModules(): array
    {
        return array_values(array_diff(BusinessModule::values(), $this->excludedModules()));
    }
}
