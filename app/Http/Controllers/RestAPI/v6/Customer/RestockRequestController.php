<?php

namespace App\Http\Controllers\RestAPI\v6\Customer;

use App\Events\RestockRequestedEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Customer\RestockRequest\AddRequest;
use App\Http\Requests\Customer\RestockRequest\DeleteRequest;
use App\Http\Resources\V6\Customer\RestockRequestResource;
use App\Services\New\GuestUserService;
use App\Services\New\ProductRetailService;
use App\Services\New\RestockProductCustomerService;
use App\Services\New\RestockProductService;
use App\Traits\CustomerOwnerTrait;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class RestockRequestController extends BaseApiController
{
    use CustomerOwnerTrait;

    public function __construct(
        private readonly RestockProductService $restockProductService,
        private readonly RestockProductCustomerService $restockProductCustomerService,
        private readonly ProductRetailService $productRetailService,
        private readonly GuestUserService $guestUserService,
    ) {}

    #[ApiDoc(
        summary: 'Restock requests of the authenticated customer',
        tag: 'Restock Request',
        query: ['limit' => 'nullable|integer', 'offset' => 'nullable|integer'],
        status: [401],
    )]
    public function getList(Request $request): JsonResponse
    {
        $listArgs = $this->listArgs(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);

        $restockRequests = $this->restockProductService->getList(
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
            relations: $this->listRelations(),
            withCount: ['restockProductCustomers'],
            filters: [RestockProductService::FILTER_CUSTOMER_ID => $request->user('api')->id],
            sortBy: RestockProductService::SORT_RECENTLY_UPDATED,
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => RestockRequestResource::collection($restockRequests),
                'params' => $this->paramsFormatter(['limit' => $listArgs['limit']]),
                'pagination' => $this->paginateFormatter($restockRequests),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Ask to be notified when an out-of-stock product variant is back',
        description: 'Send a bearer token. A guest_id alone is refused, as in the customer app. Variant choices are posted as color and choice_* fields.',
        tag: 'Restock Request',
        status: [401, 403, 404, 409, 422],
        auth: false,
        guard: 'api',
    )]
    public function create(AddRequest $request): JsonResponse
    {
        $owner = $this->resolveCustomerOwner($request);

        if ($owner === null) {
            return $this->customerOwnerNotResolved();
        }

        if ($owner['is_guest']) {
            return $this->responseFormatter(config: config('response.restock_request_sign_in_required'));
        }

        $product = $this->productRetailService->findActiveBy(filters: ['id' => $request['id']], relations: ['seller']);

        if ($product === null) {
            return $this->responseFormatter(config: config('response.restock_request_product_not_found'));
        }

        $variant = $this->restockProductService->buildVariantCode(
            colorName: $request->getColorName(),
            choiceOptions: json_decode((string) $product['choice_options']) ?? [],
            choiceValues: $request->all(),
        );

        $restockRequested = new RestockRequestedEvent(product: $product, variant: $variant, customerId: (int) $owner['id']);
        event($restockRequested);
        $restockRequest = $restockRequested->restockRequest;

        if ($restockRequest === null) {
            return $this->responseFormatter(config: config('response.restock_request_already_sent'));
        }

        return $this->responseFormatter(
            config: config('response.restock_request_sent'),
            content: ['topic' => getRestockProductFCMTopic(restockRequest: $restockRequest)],
        );
    }

    #[ApiDoc(
        summary: 'Remove one restock request, or all of them, for the authenticated customer',
        description: 'Send id (the restock request id) to remove one, or type=all to remove every request.',
        tag: 'Restock Request',
        status: [401, 404, 422],
    )]
    public function delete(DeleteRequest $request): JsonResponse
    {
        $params = $request->isRemovingAll()
            ? ['customer_id' => $request->user('api')->id]
            : ['restock_product_id' => (int) $request['id'], 'customer_id' => $request->user('api')->id];

        if (! $request->isRemovingAll() && $this->restockProductCustomerService->findBy(params: $params) === null) {
            return $this->responseFormatter(config: config('response.restock_request_not_found'));
        }

        DB::transaction(function () use ($params): void {
            $this->restockProductCustomerService->deleteBy(params: $params);
            $this->restockProductService->deleteWithoutCustomers();
        });

        return $this->responseFormatter(config: config('response.restock_request_removed'));
    }

    protected function guestUserService(): GuestUserService
    {
        return $this->guestUserService;
    }

    private function listRelations(): array
    {
        return [
            'product' => fn (BelongsTo $product) => $product->active()->withCount([
                'reviews' => fn ($reviews) => $reviews->active()->whereNull('delivery_man_id'),
            ]),
            'product.rating',
        ];
    }
}
