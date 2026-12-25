<?php

namespace App\Http\Controllers\RestAPI\v6\Customer;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Customer\ClearanceSaleProductResource;
use App\Http\Resources\V6\Customer\ClearanceSaleResource;
use App\Services\New\Clearance\StockClearanceProductService;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\ProductRetailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ClearanceSaleController extends BaseApiController
{
    public function __construct(
        private readonly StockClearanceSetupService $stockClearanceSetupService,
        private readonly StockClearanceProductService $stockClearanceProductService,
    ) {}

    #[ApiDoc(
        summary: 'The running clearance sale setup',
        description: 'data is null when no clearance sale is running.',
        tag: 'Clearance Sale',
    )]
    public function getSetup(): JsonResponse
    {
        $setup = $this->stockClearanceSetupService->findCachedRunningSetup(setupBy: StockClearanceSetupService::SETUP_BY_ADMIN);

        $isRunning = $setup !== null && $setup->is_active;

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => $isRunning ? new ClearanceSaleResource($setup) : null],
        );
    }

    #[ApiDoc(
        summary: 'Products currently on clearance',
        tag: 'Clearance Sale',
        query: ['limit' => 'nullable|string', 'offset' => 'nullable|integer'],
    )]
    public function getProducts(Request $request): JsonResponse
    {
        $args = [
            'search' => $request->query('search'),
        ];
        ['limit' => $limit, 'offset' => $offset] = $this->listArgsAllowingAll(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);

        $products = $this->stockClearanceProductService->getRunningProducts(
            dataLimit: $limit,
            page: $offset,
            relations: ['product.seller.shop', ...ProductRetailService::activeClearanceSaleRelation(relationPath: 'product.'.ProductRetailService::CLEARANCE_SALE_RELATION)],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => ClearanceSaleProductResource::collection($products),
                'params' => $this->paramsFormatter($args),
                'pagination' => $this->paginateFormatter($products),
            ],
        );
    }
}
