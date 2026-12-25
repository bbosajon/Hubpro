<?php

namespace App\Http\Controllers\Admin\Product;

use App\Exports\BrandListExport;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Admin\Brand\AddRequest;
use App\Http\Requests\Admin\Brand\DeleteRequest;
use App\Http\Requests\Admin\Brand\UpdateRequest;
use App\Services\New\BannerService;
use App\Services\New\BrandService;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductRetailService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BrandController extends BaseController
{
    public function __construct(
        private readonly BrandService $brandService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly ProductRetailService $productService,
        private readonly BannerService $bannerService,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $settings = $this->businessSettingService
            ->getList(dataLimit: 'all', filters: ['type' => ['pagination_limit']])
            ->pluck('value', 'type');

        $brands = $this->brandService->getList(
            searchValue: $request->get('searchValue'),
            dataLimit: $settings->get('pagination_limit'),
            relations: ['translations', 'storage', 'seo'],
            withCount: ['brandAllProducts', 'brandProductOrderDetails'],
        );

        $language = getContentLanguages();

        return view('admin-views.brand.list', [
            'brands' => $brands,
            'language' => $language,
            'defaultLanguage' => getSystemDefaultLanguage(),
        ]);
    }

    public function getAddView(): View
    {
        $language = getContentLanguages();

        return view('admin-views.brand.add-new', [
            'language' => $language,
            'defaultLanguage' => getSystemDefaultLanguage(),
        ]);
    }

    public function getUpdateView(string|int $id): View|RedirectResponse
    {
        $brand = $this->brandService->find(id: $id);

        if ($brand === null) {
            ToastMagic::error(translate('Not found'));

            return redirect()->route('admin.retail.brand.list');
        }

        $language = getContentLanguages();

        return view('admin-views.brand.edit', [
            'brand' => $brand,
            'language' => $language,
            'defaultLanguage' => getSystemDefaultLanguage(),
        ]);
    }

    public function getEditForm(string $id): View
    {
        $brand = $this->brandService->find(id: (int) $id);

        abort_if($brand === null, 404);

        return view('admin-views.brand.offcanvas._brand-edit', [
            'brand' => $brand,
            'language' => getContentLanguages(),
            'defaultLanguage' => getSystemDefaultLanguage(),
        ]);
    }

    public function add(AddRequest $request): RedirectResponse
    {
        $this->brandService->create(
            data: $request->all(),
            image: $request->file('image'),
            metaImage: $request->file('meta_image')
        );

        updateSetupGuideCacheKey(key: 'brand_setup', panel: 'admin');
        ToastMagic::success(translate('Brand added successfully'));

        return redirect()->route('admin.retail.brand.list');
    }

    public function update(UpdateRequest $request, string|int $id): RedirectResponse
    {
        $brand = $this->brandService->update(
            id: $id,
            data: $request->all(),
            image: $request->file('image'),
            metaImage: $request->file('meta_image')
        );

        if ($brand === null) {
            ToastMagic::error(translate('Not found'));

            return redirect()->route('admin.retail.brand.list');
        }

        updateSetupGuideCacheKey(key: 'brand_setup', panel: 'admin');
        ToastMagic::success(translate('Brand updated successfully'));

        return redirect()->route('admin.retail.brand.list');
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $isUpdated = $this->brandService->updateStatus(id: $request['id'], status: (bool) $request->get('status', 0));

        return $isUpdated
            ? response()->json(['success' => 1, 'message' => translate(':item updated successfully', ['item' => translate('Status')])])
            : response()->json(['success' => 0, 'message' => translate('Brand not found.')], 404);
    }

    public function delete(DeleteRequest $request): RedirectResponse
    {
        $brand = $this->brandService->find(id: $request['id'], relations: []);

        $isDeleted = $brand !== null && DB::transaction(function () use ($brand, $request): bool {
            $this->productService->updateShift(
                type: ProductRetailService::SHIFT_BRAND,
                fromId: $brand->id,
                toId: $request['brand_id'],
            );

            $isDeleted = $this->brandService->delete(id: $brand->id);
            $this->bannerService->unpublishByResource(resourceType: BannerService::RESOURCE_BRAND, resourceId: $brand->id);

            return $isDeleted;
        });

        $isDeleted
            ? ToastMagic::success(translate('Brand deleted successfully'))
            : ToastMagic::error(translate('Not found'));

        return redirect()->route('admin.retail.brand.list');
    }

    public function exportList(Request $request): BinaryFileResponse
    {
        $searchValue = $request->get('searchValue');
        $brands = $this->brandService->getList(
            searchValue: $searchValue,
            dataLimit: 'all',
            relations: ['storage', 'seo'],
            withCount: ['brandAllProducts', 'brandProductOrderDetails'],
        );
        $counts = $this->brandService->getStatusCounts();

        return Excel::download(new BrandListExport([
            'brands' => $brands,
            'search' => $searchValue,
            'active' => $counts['active'],
            'inactive' => $counts['inactive'],
        ]), 'Brand-list.xlsx');
    }

    public function loadMoreBrands(Request $request): JsonResponse
    {
        $page = (int) $request->input('page', 1);
        $filterBrands = $this->brandService->getList(dataLimit: 8, page: $page, relations: ['storage']);

        $visibleLimit = $filterBrands->perPage();
        $totalBrands = $filterBrands->total();

        return response()->json([
            'html' => view('admin-views.partials.product-filters._filter-brands', [
                'filterBrands' => $filterBrands,
                'oldBrands' => $request['filter_brand_old_ids'] ? json_decode($request['filter_brand_old_ids']) : [],
            ])->render(),
            'visibleLimit' => $visibleLimit,
            'hiddenCount' => max(0, $totalBrands - ($page * $visibleLimit)),
            'totalBrands' => $totalBrands,
        ]);
    }
}
