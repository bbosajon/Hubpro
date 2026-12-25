<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Vendor\Product\BarcodeGenerateRequest;
use App\Http\Requests\Vendor\Product\QuantityUpdateRequest;
use App\Http\Resources\V6\Vendor\ProductListResource;
use App\Services\New\ProductRetailService;
use Barryvdh\DomPDF\PDF;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ProductStockController extends BaseApiController
{
    private const STOCK_OUT_RELATIONS = ['seoInfo', 'digitalProductAuthors', 'digitalProductPublishingHouse', 'clearanceSale'];

    private const STATUS_ONE_PRODUCT = 'one_product';

    private const STATUS_MULTIPLE_PRODUCT = 'multiple_product';

    private const BARCODE_VIEWS = [
        ProductRetailService::BARCODE_LAYOUT_DEFAULT => 'vendor-views.product.barcode-pdf',
        ProductRetailService::BARCODE_LAYOUT_COMPACT => 'vendor-views.product.barcode-pdf-compact',
    ];

    private const BARCODE_STREAM_ROUTE = 'api.v6.seller.products.barcode-pdf';

    private const BARCODE_LINK_MINUTES = 15;

    private const COMPACT_LABEL_PAPER_POINTS = [0, 0, 111.6, 61.2];

    public function __construct(
        private readonly ProductRetailService $productService,
    ) {}

    #[ApiDoc(
        summary: 'Approved physical products of the authenticated seller below the stock limit',
        description: 'The limit is the seller stock limit, or the business stock limit when the seller has none. A product is listed when its total stock or the stock of any of its variations is at or below the limit, so a limit of zero lists products with no stock left in total or in a variation.',
        tag: 'Product Stock (Seller)',
        query: [
            'limit' => 'nullable|integer',
            'offset' => 'nullable|integer',
        ],
        status: [401],
        guard: 'seller',
    )]
    public function getStockOutList(Request $request): JsonResponse
    {
        $args = $request->only(['limit', 'offset']);
        $seller = $request->attributes->get('seller');

        $listArgs = $this->listArgs(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);

        $products = $this->productService->getStockLimitList(
            stockLimit: $this->stockLimit(sellerStockLimit: $seller['stock_limit']),
            dataLimit: $listArgs['limit'],
            page: $listArgs['offset'],
            relations: [...self::STOCK_OUT_RELATIONS, 'clearanceSale' => fn ($query) => $query->active()],
            withCount: ['reviews'],
            filters: [
                'added_by' => ProductRetailService::ADDED_BY_SELLER,
                'seller_id' => (int) $seller->id,
                'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
                'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            ],
        );

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => ProductListResource::collection($products->getCollection())->resolve(),
                'params' => $this->paramsFormatter($args),
                'pagination' => $this->paginateFormatter($products),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Whether one or several approved physical products of the authenticated seller are below the stock limit',
        tag: 'Product Stock (Seller)',
        status: [401],
        guard: 'seller',
    )]
    public function getStockLimitStatus(Request $request): JsonResponse
    {
        $seller = $request->attributes->get('seller');

        $products = $this->productService->getStockLimitList(
            stockLimit: $this->stockLimit(sellerStockLimit: $seller['stock_limit'] ?? 0),
            dataLimit: 1,
            page: 1,
            filters: [
                'added_by' => ProductRetailService::ADDED_BY_SELLER,
                'seller_id' => (int) $seller->id,
                'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
                'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            ],
        );

        $data = $products->total() === 1
            ? ['status' => self::STATUS_ONE_PRODUCT, 'product_count' => 1, 'product' => ProductListResource::make($products->first())->resolve()]
            : ['status' => self::STATUS_MULTIPLE_PRODUCT, 'product_count' => $products->total()];

        return $this->responseFormatter(config: config('response.data_fetched'), content: ['data' => $data]);
    }

    #[ApiDoc(
        summary: 'Set the stock and variation-wise stock of a product owned by the authenticated seller',
        description: 'variation accepts a list or a JSON string of type, price, sku and qty. Customers waiting on a restock are notified when stock returns.',
        tag: 'Product Stock (Seller)',
        status: [401, 404, 422],
        guard: 'seller',
    )]
    public function updateQuantity(QuantityUpdateRequest $request, int $id): JsonResponse
    {
        $product = $this->productService->findSellerProductBy(
            sellerId: (int) $request->attributes->get('seller')->id,
            filters: ['id' => $id],
            relations: ['retailDetail'],
        );

        if ($product === null) {
            return $this->notFoundResponse();
        }

        $updatedProduct = $this->productService->updateStockAndVariation(
            id: $product->id,
            currentStock: (int) $request->validated('current_stock'),
            variation: $request->variations(),
        );

        if ($updatedProduct === null) {
            return $this->notFoundResponse();
        }

        $this->productService->updateRestockRequestListAndNotify(product: $product, updatedProduct: $updatedProduct);

        return $this->responseFormatter(
            config: config('response.product_quantity_updated'),
            content: ['data' => ProductListResource::make($updatedProduct)->resolve()],
        );
    }

    #[ApiDoc(
        summary: 'Render a barcode PDF sheet for a product owned by the authenticated seller',
        description: 'Returns a signed link, valid for 15 minutes, that streams the barcode PDF inline. Nothing is stored on the server.',
        tag: 'Product Stock (Seller)',
        query: [
            'quantity' => 'required|integer|min:1|max:270',
            'layout' => 'nullable|string|in:default,compact|default:default',
        ],
        hints: [
            'quantity' => 'Number of labels to print.',
            'layout' => 'default: A4 sheet of labels with shop name, product name, price, bars and code. compact: one 1.55in x 0.85in sticker per page with bars and code only, same as the Compact label option in the vendor panel.',
        ],
        status: [401, 404, 422],
        guard: 'seller',
    )]
    public function generateBarcode(BarcodeGenerateRequest $request, int $id): JsonResponse
    {
        $product = $this->productService->findSellerProductBy(
            sellerId: (int) $request->attributes->get('seller')->id,
            filters: ['id' => $id],
            relations: ['seller.shop'],
            withCount: ['reviews'],
        );

        if ($product === null) {
            return $this->notFoundResponse();
        }

        if (! isset($product->code)) {
            return $this->responseFormatter(
                config: config('response.product_barcode_code_missing'),
                errors: [['error_code' => 'code', 'message' => translate('Please update product code!')]],
            );
        }

        $sheet = $this->productService->getBarcodeSheet(
            quantity: (int) $request->validated('quantity'),
            layout: $request->validated('layout'),
        );

        $url = URL::temporarySignedRoute(
            name: self::BARCODE_STREAM_ROUTE,
            expiration: now()->addMinutes(self::BARCODE_LINK_MINUTES),
            parameters: [
                'id' => (int) $product->id,
                'seller' => (int) $request->attributes->get('seller')->id,
                'quantity' => (int) $request->validated('quantity'),
                'layout' => $sheet['layout'],
            ],
        );

        return $this->responseFormatter(
            config: config('response.product_barcode_generated'),
            content: ['data' => $url],
        );
    }

    public function streamBarcode(Request $request, string $id): JsonResponse|Response
    {
        $product = $this->productService->findSellerProductBy(
            sellerId: (int) $request->query('seller'),
            filters: ['id' => (int) $id],
            relations: ['seller.shop'],
            withCount: ['reviews'],
        );

        if ($product === null || ! isset($product->code)) {
            return $this->notFoundResponse();
        }

        $quantity = (int) $request->query('quantity');
        $sheet = $this->productService->getBarcodeSheet(quantity: $quantity, layout: $request->query('layout'));

        $pdf = app()->make(PDF::class);
        $pdf->loadView(self::BARCODE_VIEWS[$sheet['layout']], [
            'product' => $product,
            'quantity' => $quantity,
            'barcodes' => $sheet['pages'],
        ]);

        if ($sheet['layout'] === ProductRetailService::BARCODE_LAYOUT_COMPACT) {
            $pdf->setPaper(self::COMPACT_LABEL_PAPER_POINTS);
        }

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="barcode-'.(int) $product->id.'.pdf"',
        ]);
    }

    private function stockLimit(mixed $sellerStockLimit): int
    {
        return (int) ($sellerStockLimit <= 0 ? getWebConfig(name: 'stock_limit') : $sellerStockLimit);
    }

    private function notFoundResponse(): JsonResponse
    {
        return $this->responseFormatter(
            config: config('response.data_not_found'),
            errors: [['error_code' => 'product', 'message' => translate('Product not found')]],
        );
    }
}
