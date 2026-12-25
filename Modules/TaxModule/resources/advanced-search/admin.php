<?php

use App\Enums\BusinessModule;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Services\New\TaxService;

return [
    'sources' => [
        BusinessModule::RETAIL => [
            'tax_rules' => [
                'service' => TaxService::class,
                'model' => Tax::class,
                'label' => translate('Retail tax rules'),
                'permission' => 'settings.business',
                'title' => ['name'],
                'image' => null,
                'image_type' => 'backend-basic',
                'route' => 'admin.settings.vat-tax.tax-list-retail',
                'route_parameters' => ['searchValue' => 'name'],
                'filters' => ['business_module' => BusinessModule::RETAIL],
                'data_limit' => 5,
            ],
        ],
    ],
];
