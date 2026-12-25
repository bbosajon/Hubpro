<script type="application/json" id="blog-category-config">@json(['defaultLanguage' => $defaultLanguage, 'searchRoute' => route('admin.settings.content.blog.category.search'), 'fetchFailedMessage' => translate('Failed to fetch categories')])</script>
<script src="{{ dynamicAsset(path: 'public/Modules/Blog/module-assets/js/admin/blog-category.js') }}"></script>
