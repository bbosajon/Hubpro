<?php

namespace App\Http\Controllers\Web\v6\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Shop\ToggleRequest;
use App\Services\New\BusinessSettingService;
use App\Services\New\ShopFollowerService;
use App\Services\New\ShopService;
use Illuminate\Http\JsonResponse;

class FollowerController extends Controller
{
    public function __construct(
        private readonly ShopFollowerService $shopFollowerService,
        private readonly ShopService $shopService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    public function toggle(ToggleRequest $request): JsonResponse
    {
        if (! auth('customer')->check()) {
            return response()->json([
                'message' => translate('Login first'),
                'value' => 0,
            ]);
        }

        $shopId = (int) $request['shop_id'];

        if ($this->isVendorShopHidden(shopId: $shopId)) {
            return response()->json([
                'message' => translate('Shop is unavailable'),
                'value' => 0,
            ]);
        }

        $isFollowing = $this->shopFollowerService->toggleFollow(
            customerId: (int) auth('customer')->id(),
            shopId: $shopId,
        );

        return response()->json([
            'text' => $isFollowing ? translate('Unfollow') : translate('Follow'),
            'message' => ($isFollowing ? translate('Followed successfully') : translate('Unfollowed successfully')).'!',
            'value' => $isFollowing ? 1 : 2,
            'followers' => $this->shopFollowerService->count(filters: ['shop_id' => $shopId]),
        ]);
    }

    private function isVendorShopHidden(int $shopId): bool
    {
        return $this->businessSettingService->isSingleVendorMode()
            && $this->shopService->findBy(params: ['id' => $shopId])?->author_type !== ShopService::AUTHOR_TYPE_ADMIN;
    }
}
