<?php

namespace Modules\TaxModule\app\Services\New;

use App\Enums\CacheGroup;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\TaxModule\app\Models\Taxable;

class TaxableService extends BaseService
{
    private const TAX_FOR_ORDERS = 'tax_for_orders';

    public function __construct(Taxable $taxable)
    {
        parent::__construct($taxable);
    }

    /** @param  array<int|string, array<int, int|string>>  $taxIdsByTaxableId */
    public function replaceOrderTaxes(string $taxableType, array $taxIdsByTaxableId, int|string $systemTaxSetupId): void
    {
        $rows = [];

        foreach ($taxIdsByTaxableId as $taxableId => $taxIds) {
            foreach ($taxIds as $taxId) {
                $rows[] = [
                    'taxable_type' => $taxableType,
                    'taxable_id' => $taxableId,
                    'system_tax_setup_id' => $systemTaxSetupId,
                    'tax_id' => $taxId,
                    'tax_for' => self::TAX_FOR_ORDERS,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        DB::transaction(function () use ($taxableType, $taxIdsByTaxableId, $rows): void {
            $this->query()
                ->where('tax_for', self::TAX_FOR_ORDERS)
                ->where('taxable_type', $taxableType)
                ->whereIn('taxable_id', array_keys($taxIdsByTaxableId) ?: [0])
                ->delete();

            if ($rows !== []) {
                $this->query()->insert($rows);
            }
        });

        AppCache::forgetGroup(CacheGroup::SETTINGS);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create($data);
    }

    public function deleteBy(array $params): int
    {
        $records = $this->query();

        $this->applyFilters($records, $params);

        return $records->delete();
    }
}
