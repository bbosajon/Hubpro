<?php

namespace Modules\TaxModule\app\Http\Controllers\Api\v3;

use App\Models\Seller;
use App\Services\New\ShopService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;
use Modules\TaxModule\app\Services\New\OrderTransactionService;

class VendorTaxReportController extends Controller
{
    public function __construct(
        private readonly ShopService $shopService,
        private readonly OrderTransactionService $orderTransactionService,
    ) {}

    public static function apiTaxReportDateRange($request): string
    {
        if (isset($request['start_date']) && ! is_null($request['start_date']) && isset($request['end_date']) && ! is_null($request['end_date'])) {
            $startFormatted = Carbon::parse($request['start_date'])->format('m/d/Y');
            $endFormatted = Carbon::parse($request['end_date'])->format('m/d/Y');
            $dateRange = $startFormatted.' - '.$endFormatted;
        } else {
            $dateRange = now()->subDays(6)->format('m/d/Y').' - '.now()->format('m/d/Y');
        }

        return $dateRange;
    }

    public function vendorWiseTaxes(Request $request)
    {
        $vendor = $request['seller'];
        $dateRange = $this->apiTaxReportDateRange(request: $request);
        [$startDate, $endDate] = explode(' - ', $dateRange);
        $startDate = Carbon::createFromFormat('m/d/Y', trim($startDate))->startOfDay();
        $endDate = Carbon::createFromFormat('m/d/Y', trim($endDate))->endOfDay();

        $shop = $this->shopService->findBy(params: ['author_type' => 'vendor', 'seller_id' => $vendor['id']]);
        $searchValue = empty($request['search']) ? null : $request['search'];

        $summaryTransactions = $this->orderTransactionService->getShopTaxReportList(
            shopId: $shop?->id,
            searchValue: $searchValue,
            from: $startDate,
            to: $endDate,
            relations: ['orderTaxes'],
            columns: ['id', 'order_id', 'order_amount', 'tax'],
        );

        $typeWiseTaxesList = [];
        foreach ($summaryTransactions->pluck('orderTaxes')->flatten()->groupBy('tax_on')->sortKeys() as $type => $orderTaxItem) {
            $typeName = $type == 'basic' ? 'Order Tax' : ucwords(str_replace('_', ' ', $type));

            $taxItemArr = [
                'name' => $typeName,
            ];
            foreach ($orderTaxItem->groupBy('tax_name') as $taxItemKey => $orderTax) {
                $taxItemArr['data'][] = [
                    'name' => ucwords($taxItemKey),
                    'tax_rate' => $orderTax->first()->tax_rate,
                    'total_amount' => $orderTax->sum('tax_amount'),
                ];
            }
            $typeWiseTaxesList[] = $taxItemArr;
        }

        $totalOrders = count($summaryTransactions);
        $totalOrderAmount = $summaryTransactions->sum('order_amount');
        $totalTax = $summaryTransactions->sum('tax');

        $page = $request['offset'] ?? 1;
        $perPage = $request['limit'] ?? 10;

        $pageTransactions = $this->orderTransactionService->getShopTaxReportPage(
            shopId: $shop?->id,
            searchValue: $searchValue,
            from: $startDate,
            to: $endDate,
            page: $page,
            dataLimit: $perPage,
            relations: ['seller', 'shop.seller', 'orderTaxes.tax', 'order'],
        );

        $pageTransactions = $pageTransactions->map(function ($orderTransaction) {
            $this->exposeOwnSellerFields($orderTransaction->seller);
            $this->exposeOwnSellerFields($orderTransaction->shop?->seller);
            $orderTaxItemData = [];
            foreach ($orderTransaction?->orderTaxes?->flatten()->groupBy('tax_on')->sortKeys() as $orderTaxItemKey => $orderTaxItem) {
                $taxItemData = [
                    'group_name' => $orderTaxItemKey == 'basic' ? 'Order Tax' : ucwords(str_replace('_', ' ', $orderTaxItemKey)),
                ];
                foreach ($orderTaxItem->groupBy('tax_name') as $taxItemKey => $orderTax) {
                    $taxItemData['data'][] = [
                        'name' => $taxItemKey,
                        'tax_amount' => $orderTax->sum('tax_amount'),
                    ];
                }
                $orderTaxItemData[] = $taxItemData;
            }
            $data = [
                'total_vat_amount' => $orderTransaction->getRawOriginal('tax'),
                'all_vat_groups' => $orderTaxItemData,
            ];
            $orderTransaction['vat_amount_formats'] = $data;

            return $orderTransaction;
        });

        $orderTransactionsList = new LengthAwarePaginator(
            $pageTransactions->values(),
            $summaryTransactions->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );

        return response()->json([
            'total_tax' => $totalTax,
            'total_orders' => $totalOrders,
            'total_order_amount' => $totalOrderAmount,
            'total_size' => $orderTransactionsList->total(),
            'limit' => $request['limit'],
            'offset' => $request['offset'],
            'type_wise_taxes_list' => $typeWiseTaxesList,
            'order_transactions' => $orderTransactionsList->values(),
        ]);
    }

    private function exposeOwnSellerFields(?Seller $seller): void
    {
        if ($seller === null) {
            return;
        }

        $seller->makeVisible(['bank_name', 'branch', 'account_no', 'holder_name', 'auth_token', 'cm_firebase_token', 'cm_firebase_token_web']);
        $seller->setAttribute('auth_token', null);
        $seller->setAttribute('cm_firebase_token', null);
        $seller->setAttribute('cm_firebase_token_web', null);
    }
}
