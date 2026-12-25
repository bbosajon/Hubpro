<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\View\Composers\Web\HeaderComposer;
use Illuminate\Http\JsonResponse;

class PublishingHouseController extends Controller
{
    private const HEADER_MENU_ITEMS_VIEW_KEY = 'header_publishing_house_items';

    public function getHeaderMenuItems(): JsonResponse
    {
        $view = themeViewName(key: self::HEADER_MENU_ITEMS_VIEW_KEY);

        abort_unless((bool) getWebConfig(name: 'digital_product'), 404);

        return response()->json([
            'html' => view($view, [
                'publishingHouseOffset' => HeaderComposer::PUBLISHING_HOUSE_LIMIT,
                'publishingHouseLimit' => null,
            ])->render(),
        ]);
    }
}
