<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Category\ChildrenRequest;
use App\Http\Requests\Customer\Category\FindWhatYouNeedRequest;
use App\Http\Requests\Customer\Category\ListRequest;
use App\Http\Requests\Customer\Category\MenuBranchRequest;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\RobotsMetaContentService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class CategoryController extends Controller
{
    private const UNSUPPORTED_THEMES = ['theme_fashion', 'theme_aster'];

    private const LIST_VIEW = 'web-views.products.categories';

    private const CHILD_LIST_PARTIAL = 'web-views.partials._category-list-ajax';

    private const MENU_BRANCH_VIEW_KEY = 'home_category_menu_branch';

    private const FIND_WHAT_YOU_NEED_SLIDES_VIEW_KEY = 'home_find_what_you_need_slides';

    private const FIND_WHAT_YOU_NEED_SLIDER_SLIDES_VIEW_KEY = 'home_find_what_you_need_slider_slides';

    public function __construct(
        private readonly CategoryService $categoryService,
        private readonly ProductRetailService $productService,
        private readonly RobotsMetaContentService $robotsMetaContentService,
    ) {}

    public function index(ListRequest $request): View|RedirectResponse
    {
        if (in_array(theme_root_path(), self::UNSUPPORTED_THEMES, true)) {
            ToastMagic::warning(translate('Not found'));

            return redirect()->route('home');
        }

        return view(self::LIST_VIEW, [
            'categories' => empty($request['search'])
                ? $this->categoryService->getCachedFacetTree(productCounts: $this->productService->getActiveCategoryCountResolver())
                : $this->categoryService->getList(
                    dataLimit: 'all',
                    filters: [CategoryService::FILTER_NAME_LIKE => $request['search']],
                    sortBy: CategoryService::SORT_LIST_PRIORITY,
                ),
            'robotsMetaContentData' => $this->robotsMetaContentService->findByPageNameOrDefault(
                pageName: RobotsMetaContentService::PAGE_NAME_CATEGORIES,
            ),
        ]);
    }

    public function getChildren(ChildrenRequest $request): JsonResponse
    {
        abort_if(in_array(theme_root_path(), self::UNSUPPORTED_THEMES, true), 404);

        return response()->json([
            'view' => view(self::CHILD_LIST_PARTIAL, [
                'category' => $this->categoryService->getWithDescendants(id: $request['id']),
            ])->render(),
        ]);
    }

    public function getMenuBranch(MenuBranchRequest $request): JsonResponse
    {
        $view = themeViewName(key: self::MENU_BRANCH_VIEW_KEY);
        $branch = $this->categoryService->getCachedMenuBranch(
            rootId: (int) $request['id'],
            productCounts: $this->productService->getActiveCategoryCountResolver(),
        );

        abort_if($branch === null, 404);

        return response()->json([
            'html' => view($view, ['category' => $branch])->render(),
        ]);
    }

    public function getFindWhatYouNeedSlides(FindWhatYouNeedRequest $request): JsonResponse
    {
        $slidesView = themeViewName(key: self::FIND_WHAT_YOU_NEED_SLIDES_VIEW_KEY);
        $sliderSlidesView = themeViewName(key: self::FIND_WHAT_YOU_NEED_SLIDER_SLIDES_VIEW_KEY);
        $page = $this->categoryService->getFindWhatYouNeedPage(
            page: (int) $request['page'],
            productCounts: $this->productService->getActiveCategoryCountResolver(),
        );

        abort_if($page['categories'] === [], 404);

        return response()->json([
            'page' => (int) $request['page'],
            'last_page' => $page['last_page'],
            'slides' => view($slidesView, ['final_category' => $page['categories']])->render(),
            'slider_slides' => view($sliderSlidesView, [
                'category_slider' => array_chunk($page['categories'], CategoryService::FIND_WHAT_YOU_NEED_SLIDE_SIZE),
            ])->render(),
        ]);
    }
}
