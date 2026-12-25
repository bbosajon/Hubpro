<?php

namespace App\Services\New;

use App\Enums\BusinessModule;
use App\Services\BaseService;
use App\Utils\CartManager;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection as SupportCollection;
use Modules\TaxModule\app\Models\OrderTax;
use Modules\TaxModule\app\Traits\VatTaxManagement;

class OrderTaxService extends BaseService
{
    use VatTaxManagement;

    public const TAX_ON_BASIC = 'basic';

    private const TAX_PAYER_VENDOR = 'vendor';

    private const ORDER_TYPE_ORDER = 'order';

    private const TAX_FOR_ORDERS = 'tax_for_orders';

    private const SELLER_TYPE_ADMIN = 'admin';

    public function __construct(OrderTax $orderTax)
    {
        parent::__construct($orderTax);
    }

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()->with($relations)->withCount($withCount);

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function createMany(array $rows): bool
    {
        return $this->query()->insert($rows);
    }

    public function deleteBy(array $params): int
    {
        $query = $this->query();

        $this->applyFilters($query, $params);

        return $query->delete();
    }

    /** @return array{amount: float|int, rate: float|int} */
    public function getAppliedProductTax(array $vendorCart, mixed $cartId, mixed $sellerId, ?string $sellerIs): array
    {
        $cartLines = collect($vendorCart['applied_tax_cart_list'])
            ->filter(fn (array $cartItem): bool => $cartItem['cart_id'] == $cartId && $cartItem['seller_id'] == $sellerId && $cartItem['seller_is'] == $sellerIs);

        return [
            'amount' => $cartLines->sum('applied_tax_amount'),
            'rate' => $cartLines->sum(fn (array $cartItem): float => $this->lineProductTaxRate(line: $cartItem)),
        ];
    }

    /** @param array{amount: float|int, rate: float|int} $appliedTax */
    public function createProductTaxes(
        int $orderId,
        array $vendorCart,
        mixed $cartId,
        array $appliedTax,
        float|int $beforeTaxAmount,
        int $quantity,
        mixed $sellerId,
        ?string $sellerIs,
    ): void {
        $taxConfig = self::getTaxSystemType(businessModule: $this->businessModule());

        foreach ($vendorCart['applied_tax_cart_list'] as $cartItem) {
            if ($cartItem['cart_id'] != $cartId) {
                continue;
            }

            foreach ($cartItem['applied_tax_ids'] as $taxItem) {
                if (! $taxItem) {
                    continue;
                }

                $this->insertOrderTax(
                    systemTaxVat: $taxConfig['SystemTaxVat'],
                    taxRate: $taxItem,
                    orderId: $orderId,
                    data: [
                        'tax_amount' => ($appliedTax['amount'] > 0 && $appliedTax['rate'] > 0) ? ($appliedTax['amount'] * $taxItem['tax_rate']) / $appliedTax['rate'] : 0,
                        'before_tax_amount' => $beforeTaxAmount,
                        'after_tax_amount' => $beforeTaxAmount + $appliedTax['amount'],
                        'quantity' => $quantity,
                        'seller_id' => $sellerId,
                        'seller_type' => $sellerIs,
                    ],
                );
            }
        }
    }

    public function createShippingTaxes(int $orderId, array $vendorCart): void
    {
        $taxConfig = self::getTaxSystemType(businessModule: $this->businessModule());
        $taxVats = collect($taxConfig['taxVats']);

        foreach ($vendorCart['applied_tax_cart_list'] as $cartItem) {
            $lineTaxAmount = (float) ($cartItem['applied_shipping_cost_tax'] ?? 0);
            $lineTaxRate = $this->lineShippingTaxRate(line: $cartItem, taxVats: $taxVats);

            foreach ($cartItem['applied_shipping_cost_tax_ids'] as $taxGroup) {
                foreach ($taxGroup['tax_ids'] as $taxId) {
                    $taxItem = $taxVats->firstWhere('id', $taxId);
                    if (! $taxItem) {
                        continue;
                    }

                    $this->insertOrderTax(
                        systemTaxVat: $taxConfig['SystemTaxVat'],
                        taxRate: $taxItem,
                        orderId: $orderId,
                        data: [
                            'tax_amount' => $this->rateShare(amount: $lineTaxAmount, rate: (float) $taxItem['tax_rate'], totalRate: $lineTaxRate),
                            'before_tax_amount' => $vendorCart['order_amount_with_tax'] - $vendorCart['total_tax_amount'],
                            'after_tax_amount' => $vendorCart['order_amount_with_tax'],
                            'quantity' => 0,
                            'seller_id' => $vendorCart['seller_id'],
                            'seller_type' => $vendorCart['seller_is'],
                        ],
                        taxOn: $taxGroup['name'],
                    );
                }
            }
        }
    }

    public function getTaxBreakdown(Collection $orderTaxes): array
    {
        return $orderTaxes->groupBy('tax_on')->sortKeys()
            ->map(fn (SupportCollection $group, string $taxOn): array => [
                'name' => $this->taxOnLabel(taxOn: $taxOn),
                'rows' => $group->groupBy('tax_name')
                    ->map(fn (SupportCollection $rows, string $taxName): array => [
                        'name' => ucwords($taxName),
                        'tax_rate' => (float) $rows->first()->tax_rate,
                        'total_amount' => (float) $rows->sum('tax_amount'),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    public function getTaxBreakdownForOrders(array|QueryBuilder|EloquentBuilder $orderIds): array
    {
        return $this->query()
            ->when(
                is_array($orderIds),
                fn (EloquentBuilder $query) => $query->whereIntegerInRaw('order_id', $orderIds),
                fn (EloquentBuilder $query) => $query->whereIn('order_id', $orderIds),
            )
            ->groupByRaw('tax_on, BINARY tax_name')
            ->orderBy('tax_on')
            ->orderByRaw('MIN(id)')
            ->selectRaw("tax_on, MIN(tax_name) as tax_name, CAST(SUBSTRING_INDEX(GROUP_CONCAT(tax_rate ORDER BY id), ',', 1) AS DECIMAL(30, 12)) as tax_rate, SUM(tax_amount) as total_amount")
            ->toBase()
            ->get()
            ->groupBy('tax_on')
            ->map(fn (SupportCollection $rows, string $taxOn): array => [
                'name' => $this->taxOnLabel(taxOn: $taxOn),
                'rows' => $rows->map(fn (object $row): array => [
                    'name' => ucwords($row->tax_name),
                    'tax_rate' => (float) $row->tax_rate,
                    'total_amount' => (float) $row->total_amount,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    public function deleteOrderTaxesForOrder(int|string $orderId): int
    {
        return $this->query()->where('order_id', $orderId)->where('tax_for', self::TAX_FOR_ORDERS)->delete();
    }

    public function createEditedOrderTaxes(object|array $order, array $taxConfig, array $taxSummary): void
    {
        $taxVats = collect($taxConfig['taxVats']);
        $seller = ['seller_id' => $order['seller_id'], 'seller_type' => $order['seller_is']];

        foreach ($taxSummary['applied_tax_cart_list'] as $line) {
            $productTaxRate = $this->lineProductTaxRate(line: $line);
            $lineAmount = $this->editedLineAmount(line: $line);
            $lineShippingAmount = (float) ($line['shipping_cost_share'] ?? 0);

            foreach ($line['applied_tax_ids'] as $taxItem) {
                if (! $taxItem) {
                    continue;
                }

                $this->insertOrderTax(
                    systemTaxVat: $taxConfig['SystemTaxVat'],
                    taxRate: $taxItem,
                    orderId: (int) $order['id'],
                    data: [
                        'tax_amount' => $this->rateShare(amount: (float) $line['applied_tax_amount'], rate: (float) $taxItem['tax_rate'], totalRate: $productTaxRate),
                        'before_tax_amount' => $lineAmount,
                        'after_tax_amount' => $lineAmount + (float) $line['applied_tax_amount'],
                        'quantity' => $line['quantity'],
                    ] + $seller,
                );
            }

            $shippingTaxRate = $this->lineShippingTaxRate(line: $line, taxVats: $taxVats);

            foreach ($line['applied_shipping_cost_tax_ids'] as $taxGroup) {
                foreach ($taxGroup['tax_ids'] as $taxId) {
                    $taxItem = $taxVats->firstWhere('id', $taxId);
                    if (! $taxItem) {
                        continue;
                    }

                    $this->insertOrderTax(
                        systemTaxVat: $taxConfig['SystemTaxVat'],
                        taxRate: $taxItem,
                        orderId: (int) $order['id'],
                        data: [
                            'tax_amount' => $this->rateShare(amount: (float) $line['applied_shipping_cost_tax'], rate: (float) $taxItem['tax_rate'], totalRate: $shippingTaxRate),
                            'before_tax_amount' => $lineShippingAmount,
                            'after_tax_amount' => $lineShippingAmount + (float) $line['applied_shipping_cost_tax'],
                            'quantity' => 0,
                        ] + $seller,
                        taxOn: $taxGroup['name'],
                    );
                }
            }
        }
    }

    private function taxOnLabel(string $taxOn): string
    {
        return $taxOn === self::TAX_ON_BASIC ? translate('Order tax') : ucwords(str_replace('_', ' ', $taxOn));
    }

    /**
     * @param  array<int, array<string, mixed>>  $cartItems
     * @param  array<int, Model>  $products
     */
    public function createPosOrderTaxes(int $orderId, array $cartItems, array $products): void
    {
        $taxConfig = self::getTaxSystemType(businessModule: $this->businessModule());

        foreach ($cartItems as $index => $cartItem) {
            $product = $products[$index] ?? null;
            $appliedTaxIds = $product === null ? [] : CartManager::getAppliedTaxIds(product: $product, taxConfig: $taxConfig);
            $appliedTaxRate = (float) collect($appliedTaxIds)->sum('tax_rate');
            $lineTaxAmount = (float) $cartItem['applied_tax_amount'] * (float) $cartItem['quantity'];
            $lineAmount = ((float) $cartItem['price'] - (float) $cartItem['discount']) * (float) $cartItem['quantity'];

            foreach ($appliedTaxIds as $taxItem) {
                $this->insertOrderTax(
                    systemTaxVat: $taxConfig['SystemTaxVat'],
                    taxRate: $taxItem,
                    orderId: $orderId,
                    data: [
                        'tax_amount' => $this->rateShare(amount: $lineTaxAmount, rate: (float) $taxItem['tax_rate'], totalRate: $appliedTaxRate),
                        'before_tax_amount' => $lineAmount,
                        'after_tax_amount' => $lineAmount + $lineTaxAmount,
                        'quantity' => $cartItem['quantity'],
                        'seller_id' => $product['user_id'],
                        'seller_type' => $product['added_by'],
                    ],
                );
            }
        }
    }

    public function lineProductTaxRate(array $line): float
    {
        return (float) collect($line['applied_tax_ids'] ?? [])->filter()->sum('tax_rate');
    }

    public function rateShare(float $amount, float $rate, float $totalRate): float
    {
        return $amount > 0 && $totalRate > 0 ? $amount * $rate / $totalRate : 0.0;
    }

    private function editedLineAmount(array $line): float
    {
        return (float) ($line['total_discounted_price'] ?? ((float) $line['price'] - (float) $line['discount']) * (float) $line['quantity']);
    }

    private function lineShippingTaxRate(array $line, SupportCollection $taxVats): float
    {
        $rate = 0.0;

        foreach ($line['applied_shipping_cost_tax_ids'] ?? [] as $taxIdGroup) {
            foreach ($taxIdGroup['tax_ids'] as $taxId) {
                $rate += (float) ($taxVats->firstWhere('id', $taxId)['tax_rate'] ?? 0);
            }
        }

        return $rate;
    }

    private function insertOrderTax(object|array $systemTaxVat, object|array $taxRate, int $orderId, array $data, string $taxOn = self::TAX_ON_BASIC): void
    {
        $this->query()->insert([
            'tax_name' => $taxRate['name'],
            'tax_type' => $systemTaxVat->tax_type,
            'tax_on' => $taxOn,
            'tax_rate' => $taxRate['tax_rate'],
            'tax_amount' => $data['tax_amount'] ?? 0,
            'before_tax_amount' => $data['before_tax_amount'] ?? 0,
            'after_tax_amount' => $data['after_tax_amount'] ?? 0,
            'tax_payer' => self::TAX_PAYER_VENDOR,
            'order_id' => $orderId,
            'order_type' => self::ORDER_TYPE_ORDER,
            'quantity' => $data['quantity'] ?? 0,
            'tax_id' => $taxRate['id'],
            'taxable_id' => '',
            'taxable_type' => '',
            'seller_id' => $data['seller_id'] ?? 0,
            'seller_type' => $data['seller_type'] ?? self::SELLER_TYPE_ADMIN,
            'system_tax_setup_id' => $systemTaxVat->id,
            'tax_for' => self::TAX_FOR_ORDERS,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
