<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Shared\OfflinePaymentMethodResource;
use App\Services\New\OfflinePaymentMethodService;
use Illuminate\Http\JsonResponse;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class OfflinePaymentMethodController extends BaseApiController
{
    public function __construct(
        private readonly OfflinePaymentMethodService $offlinePaymentMethodService,
    ) {}

    #[ApiDoc(
        summary: 'Active offline payment methods',
        tag: 'Offline Payment Method (Vendor)',
        status: [401, 403],
        guard: 'seller',
    )]
    public function getList(): JsonResponse
    {
        $methods = $this->offlinePaymentMethodService->getList(
            dataLimit: 'all',
            filters: ['status' => OfflinePaymentMethodService::STATUS_ACTIVE],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => OfflinePaymentMethodResource::collection($methods)],
        );
    }
}
