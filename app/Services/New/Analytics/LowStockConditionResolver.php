<?php

namespace App\Services\New\Analytics;

use App\Contracts\BusinessModuleServiceResolver;
use App\Enums\BusinessModule;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductService;

class LowStockConditionResolver
{
    private const SEPARATE_CHAIN_MODULES = [BusinessModule::WHOLESALE];

    public function __construct(
        private readonly BusinessModuleServiceResolver $serviceResolver,
    ) {}

    /** @return array<string, array{0: string, 1: array<int, mixed>}> */
    public function getModuleConditions(?string $businessModule): array
    {
        $conditions = [];

        foreach (self::SEPARATE_CHAIN_MODULES as $module) {
            if ($businessModule !== null && $businessModule !== $module) {
                continue;
            }

            $productService = $this->serviceResolver->resolve(businessModule: $module, service: ProductService::class);
            $stockLimit = $this->getModuleStockLimit(businessModule: $module);

            if ($productService !== null && $stockLimit !== null) {
                $conditions[$module] = $productService->getLowStockCondition(stockLimit: $stockLimit);
            }
        }

        return $conditions;
    }

    public function getModuleStockLimit(string $businessModule): ?int
    {
        return $this->serviceResolver->resolve(businessModule: $businessModule, service: BusinessSettingService::class)?->getStockLimit();
    }
}
