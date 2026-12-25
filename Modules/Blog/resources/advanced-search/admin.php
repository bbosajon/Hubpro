<?php

use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Modules\Blog\app\Services\New\BlogService;

return [
    'common_sources' => [
        'blogs' => [
            'service' => BlogService::class,
            'model' => Blog::class,
            'label' => translate('Blogs'),
            'permission' => 'settings.content',
            'title' => ['title'],
            'image' => 'thumbnail_full_url',
            'image_type' => 'backend-basic',
            'route' => 'admin.settings.content.blog.edit',
            'route_parameters' => ['id' => 'id'],
            'filters' => [],
            'data_limit' => 5,
        ],
        'blog_categories' => [
            'service' => BlogCategoryService::class,
            'model' => BlogCategory::class,
            'label' => translate('Blog categories'),
            'permission' => 'settings.content',
            'title' => ['name'],
            'image' => null,
            'image_type' => 'backend-basic',
            'route' => 'admin.settings.content.blog.view',
            'route_parameters' => ['category_id' => 'id'],
            'filters' => [],
            'data_limit' => 5,
        ],
    ],
];
