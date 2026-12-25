<?php

namespace App\Http\Controllers\Vendor;

use App\Exports\CustomerReviewListExport;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Vendor\Review\ReplyRequest;
use App\Http\Requests\Vendor\Review\StatusUpdateRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewReplyMapBuilder;
use App\Services\New\ReviewReplyService;
use App\Services\New\ReviewService;
use App\Services\New\VendorService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReviewController extends BaseController
{
    private const LIST_RELATIONS = ['product.seller.shop', 'customer', 'replies'];

    private const EXPORT_RELATIONS = ['product.seller.shop', 'customer'];

    private const PRODUCT_PICKER_RELATIONS = [];

    private const CUSTOMER_OPTION_ALL = 'all';

    private const WALKING_CUSTOMER_ID = 0;

    private const WALKING_CUSTOMER_TEXT = 'Walk-In Customer';

    private const EXPORT_ALL_PRODUCTS = 'all_products';

    private const EXPORT_ALL_CUSTOMERS = 'all_customers';

    private const EXPORT_FILE_NAME = 'Product-Review-List.xlsx';

    private const REPLY_STATUS_SETTING = 'vendor_review_reply_status';

    public function __construct(
        private readonly ReviewService $reviewService,
        private readonly ProductRetailService $productService,
        private readonly CustomerService $customerService,
        private readonly VendorService $vendorService,
        private readonly ReviewReplyService $reviewReplyService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly ReviewReplyMapBuilder $reviewReplyMapBuilder,
    ) {}

    public function index(?Request $request, ?string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        $vendorId = auth('seller')->id();
        $customerId = $request['customer_id'];

        $reviews = $this->reviewService->getList(
            searchValue: $request['searchValue'],
            dataLimit: getWebConfig('pagination_limit'),
            page: $request['page'],
            relations: self::LIST_RELATIONS,
            filters: $this->listFilters(request: $request, vendorId: $vendorId),
            sortBy: ReviewService::SORT_NEWEST_ID,
        );

        return view('vendor-views.reviews.index', [
            'reviews' => $reviews,
            'ownReplies' => $this->reviewReplyMapBuilder->build(reviews: $reviews, repliedBy: ReviewReplyService::ADDED_BY_SELLER, repliedById: (int) $vendorId),
            'products' => $this->productService->getList(
                searchValue: $request['searchValue'],
                dataLimit: getWebConfig('pagination_limit'),
                page: $request['page'],
                relations: self::PRODUCT_PICKER_RELATIONS,
                filters: [
                    'added_by' => ProductRetailService::ADDED_BY_SELLER,
                    'seller_id' => $vendorId,
                    'has_reviews' => true,
                ],
            ),
            'product' => $this->productService->find(id: $request['product_id']),
            'customer' => $this->selectedCustomer($customerId),
            'from' => $request['from'],
            'to' => $request['to'],
            'customer_id' => $customerId,
            'product_id' => $request['product_id'],
            'status' => $request['status'],
            'searchValue' => $request['searchValue'],
            'customers' => $this->customerOptions(searchValue: $request['searchValue'], vendorId: (int) $vendorId),
        ]);
    }

    public function updateStatus(StatusUpdateRequest $request): JsonResponse
    {
        $isUpdated = $this->reviewService->updateStatusForSeller(
            sellerId: (int) auth('seller')->id(),
            id: (int) $request->validated('id'),
            status: (int) $request->validated('status'),
        );

        abort_unless($isUpdated, 404);

        return response()->json([
            'status' => 1,
            'message' => translate('Review status updated successfully'),
        ]);
    }

    public function exportList(Request $request): BinaryFileResponse|RedirectResponse
    {
        $vendorId = auth('seller')->id();

        $data = [
            'data-from' => 'vendor',
            'vendor' => $this->vendorService->find(id: $vendorId),
            'reviews' => $this->reviewService->getList(
                searchValue: $request['searchValue'],
                dataLimit: 'all',
                relations: self::EXPORT_RELATIONS,
                filters: $this->listFilters(request: $request, vendorId: $vendorId),
                sortBy: ReviewService::SORT_NEWEST_ID,
            ),
            'product_name' => $request->has('product_id')
                ? $this->productService->find(id: $request['product_id'])['name']
                : self::EXPORT_ALL_PRODUCTS,
            'customer_name' => $request->has('customer_id')
                ? $this->customerService->find(id: $request['customer_id'])
                : self::EXPORT_ALL_CUSTOMERS,
            'from' => $request['from'],
            'to' => $request['to'],
            'status' => $request['status'],
            'key' => $request['searchValue'],
        ];

        return Excel::download(new CustomerReviewListExport($data), self::EXPORT_FILE_NAME);
    }

    public function addReviewReply(ReplyRequest $request): RedirectResponse
    {
        abort_unless((bool) $this->businessSettingService->getValueByType(type: self::REPLY_STATUS_SETTING), 403);

        $sellerId = (int) auth('seller')->id();
        $review = $this->reviewService->findForSeller(sellerId: $sellerId, id: (int) $request['review_id']);

        if ($review === null) {
            ToastMagic::error(translate('Review not found'));

            return back();
        }

        $this->reviewReplyService->updateBy(
            params: [
                'review_id' => $review->id,
                'added_by' => ReviewReplyService::ADDED_BY_SELLER,
                'added_by_id' => $sellerId,
            ],
            data: ['reply_text' => $request['reply_text']],
        );

        return back();
    }

    /** @return array<string, mixed> */
    private function listFilters(?Request $request, string|int $vendorId): array
    {
        $searchValue = $request['searchValue'];
        $customerId = $request['customer_id'];

        $filters = [
            'delivery_man_id' => null,
            ReviewService::FILTER_INCLUDE_INACTIVE => true,
            ReviewService::FILTER_PRODUCT_SELLER_ID => $vendorId,
        ];

        if ($request['product_id']) {
            $filters['product_id'] = $request['product_id'];
        }

        if ($customerId && $customerId !== self::CUSTOMER_OPTION_ALL) {
            $filters['customer_id'] = $customerId;
        }

        if ($request['status'] !== null && $request['status'] !== '') {
            $filters['status'] = $request['status'];
        }

        if ($request['from']) {
            $filters[ReviewService::FILTER_DATE_FROM] = $request['from'];
        }

        if ($request['to']) {
            $filters[ReviewService::FILTER_DATE_TO] = $request['to'];
        }

        if ($searchValue) {
            $filters[ReviewService::FILTER_MATCHING_PRODUCT_IDS] = $this->productService->getIds(
                filters: ['added_by' => ProductRetailService::ADDED_BY_SELLER, 'seller_id' => $vendorId],
                searchValue: $searchValue,
            );
            $filters[ReviewService::FILTER_MATCHING_CUSTOMER_IDS] = $this->customerService->getIdQueryMatchingAnyNameWord(
                searchValue: $searchValue,
            );
        }

        return $filters;
    }

    private function selectedCustomer(mixed $customerId): mixed
    {
        return $customerId && $customerId !== self::CUSTOMER_OPTION_ALL
            ? $this->customerService->find(id: $customerId)
            : self::CUSTOMER_OPTION_ALL;
    }

    /** @return array<int, array<string, mixed>> */
    private function customerOptions(?string $searchValue, int $vendorId): array
    {
        return $this->customerService->getNameOptions(searchValue: $searchValue, orderedFromSellerId: $vendorId)
            ->filter(fn ($customer): bool => $customer['id'] != self::WALKING_CUSTOMER_ID
                && $customer['text'] !== self::WALKING_CUSTOMER_TEXT)
            ->values()
            ->toArray();
    }
}
