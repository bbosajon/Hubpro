<?php

namespace Modules\Blog\app\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\Blog\app\Services\Frontend\FrontendBlogService;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Modules\Blog\app\Services\New\BlogService;

class BlogController extends Controller
{
    private const LIST_PAGE_SIZE = 7;

    private const POPULAR_PAGE_SIZE = 6;

    private const RECENT_LIST_SIZE = 5;

    private const DETAILS_POPULAR_LIST_SIZE = 3;

    public function __construct(
        private readonly FrontendBlogService $frontendBlogService,
        private readonly BlogCategoryService $blogCategoryService,
        private readonly BlogService $blogService,
    ) {}

    public function index(Request $request): View
    {
        $this->frontendBlogService->getCheckLocale(request: $request);
        $titleData = getWebConfig(name: 'blog_feature_title') ?? [];
        $subTitleData = getWebConfig(name: 'blog_feature_sub_title') ?? [];

        $blogList = $this->blogService->getActiveList(
            searchValue: $request->input('search'),
            dataLimit: self::LIST_PAGE_SIZE,
            writer: $request['writer'],
            categoryName: $request['category'],
            sortBy: BlogService::SORT_PRIORITY,
            queryString: $request->all(),
        );
        $recentBlogList = $this->blogService->getRecentActiveList(dataLimit: self::RECENT_LIST_SIZE);
        $blogCategoryList = $this->blogCategoryService->getCachedSidebarList();

        return view(VIEW_FILE_NAMES['frontend_blog_list'], [
            'blogTitle' => getLocaleKeyedValue(valuesByLocale: $titleData, locale: getDefaultLanguage()),
            'blogSubTitle' => getLocaleKeyedValue(valuesByLocale: $subTitleData, locale: getDefaultLanguage()),
            'blogList' => $blogList,
            'recentBlogList' => $recentBlogList,
            'blogCategoryList' => $blogCategoryList,
            'blogPlatform' => strpos(url()->current(), '/app') ? 'app' : 'web',
            'blogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.index' : 'frontend.blog.index',
            'popularBlogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.popular-blog' : 'frontend.blog.popular-blog',
            'blogDetailsRoute' => strpos(url()->current(), '/app') ? 'app.blog.details' : 'frontend.blog.details',
        ]);
    }

    public function getDetailsView(Request $request): View|JsonResponse|RedirectResponse
    {
        $this->frontendBlogService->getCheckLocale(request: $request);
        $isAdminPreview = $request->input('source') === 'draft' && auth('admin')->check();
        $blogData = $this->blogService->findStorefrontBySlug(slug: $request['slug'], includeUnpublished: $isAdminPreview);

        if (! $blogData) {
            if ($request->ajax()) {
                return response()->json([
                    'message' => translate('Not found'),
                    'status' => 404,
                ]);
            }
            ToastMagic::error(translate('Not found'));

            return redirect()->back();
        }

        $draftData = json_decode($blogData['draft_data'] ?? '', true);
        if ($isAdminPreview && ! empty($draftData)) {
            $translatedData = $this->blogService->getDraftTranslations(id: $blogData['id'], locale: getDefaultLanguage());
            $draftCategory = $this->blogCategoryService->find(id: $draftData['category_id'] ?? 0);
            $blogData->title = $translatedData?->firstWhere('key', 'title')?->value ?? $draftData['title'] ?? '';
            $blogData->description = $translatedData?->firstWhere('key', 'description')?->value ?? $draftData['description'] ?? '';
            $blogData->category = $draftCategory;
            $blogData->writer = $draftData['writer'] ?? '';
            $blogData->publish_date = $draftData['publish_date'] ?? '';
            $blogData->image = $blogData?->draft_image ?? null;
        }

        if ($request->input('source') == '' && ! in_array($blogData['id'], session('user_visited_blog_ids', []))) {
            session(['user_visited_blog_ids' => [$blogData['id']]]);
            $this->blogService->incrementClickCount(blog: $blogData);
        }

        $popularBlogList = $this->blogService->getLatestList(dataLimit: self::DETAILS_POPULAR_LIST_SIZE);
        $articleLinks = $this->frontendBlogService->getModifiedDescriptionLinks(description: $blogData['description']);
        $updatedDescription = $this->frontendBlogService->getModifiedDescription(description: $blogData['description']);

        return view(VIEW_FILE_NAMES['frontend_blog_details_view'], [
            'blogData' => $blogData,
            'popularBlogList' => $popularBlogList,
            'articleLinks' => $articleLinks,
            'updatedDescription' => $updatedDescription,
            'blogPlatform' => strpos(url()->current(), '/app') ? 'app' : 'web',
            'blogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.index' : 'frontend.blog.index',
            'popularBlogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.popular-blog' : 'frontend.blog.popular-blog',
            'blogDetailsRoute' => strpos(url()->current(), '/app') ? 'app.blog.details' : 'frontend.blog.details',
        ]);
    }

    public function getPopularBlogs(Request $request): View
    {
        $popularBlogList = $this->blogService->getActiveList(
            searchValue: $request->input('search'),
            dataLimit: self::POPULAR_PAGE_SIZE,
            writer: $request['writer'],
            categoryName: $request['category'],
            sortBy: BlogService::SORT_MOST_CLICKED,
            queryString: $request->all(),
        );
        $recentBlogList = $this->blogService->getRecentActiveList(dataLimit: self::RECENT_LIST_SIZE);
        $blogCategoryList = $this->blogCategoryService->getCachedSidebarList();

        return view(VIEW_FILE_NAMES['frontend_popular_blogs_view'], [
            'popularBlogList' => $popularBlogList,
            'blogCategoryList' => $blogCategoryList,
            'recentBlogList' => $recentBlogList,
            'blogPlatform' => strpos(url()->current(), '/app') ? 'app' : 'web',
            'blogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.index' : 'frontend.blog.index',
            'popularBlogListRoute' => strpos(url()->current(), '/app') ? 'app.blog.popular-blog' : 'frontend.blog.popular-blog',
            'blogDetailsRoute' => strpos(url()->current(), '/app') ? 'app.blog.details' : 'frontend.blog.details',
        ]);
    }
}
