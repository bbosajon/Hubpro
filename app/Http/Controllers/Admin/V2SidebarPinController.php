<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SidebarPin\ToggleRequest;
use App\Services\New\V2SidebarPinService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class V2SidebarPinController extends Controller
{
    public function __construct(private readonly V2SidebarPinService $v2SidebarPinService) {}

    public function index(): JsonResponse
    {
        $admin = auth('admin')->user();
        if (! $admin) {
            return response()->json(['pins' => []]);
        }

        return response()->json([
            'pins' => $this->v2SidebarPinService->getPinIds(userType: V2SidebarPinService::TYPE_ADMIN, userId: (int) $admin->id),
        ]);
    }

    public function toggle(ToggleRequest $request): JsonResponse
    {
        $admin = auth('admin')->user();
        if (! $admin) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }

        $pinId = (string) $request->input('id');
        $userId = (int) $admin->id;

        if ((string) $request->input('action') === 'add') {
            $this->v2SidebarPinService->addPin(userType: V2SidebarPinService::TYPE_ADMIN, userId: $userId, pinId: $pinId);
        } else {
            $this->v2SidebarPinService->deleteBy(params: ['user_type' => V2SidebarPinService::TYPE_ADMIN, 'user_id' => $userId, 'pin_id' => $pinId]);
        }

        return response()->json([
            'pins' => $this->v2SidebarPinService->getPinIds(userType: V2SidebarPinService::TYPE_ADMIN, userId: $userId),
        ]);
    }

    public function replace(Request $request): JsonResponse
    {
        $admin = auth('admin')->user();
        if (! $admin) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }

        $pins = (array) $request->input('pins', []);
        $pins = array_values(array_unique(array_filter(array_map(static function ($p) {
            return is_string($p) ? trim($p) : '';
        }, $pins))));
        $pins = array_slice(array_filter($pins, static fn ($p) => mb_strlen($p) <= 190), 0, 500);

        $userId = (int) $admin->id;
        $this->v2SidebarPinService->replacePinIds(userType: V2SidebarPinService::TYPE_ADMIN, userId: $userId, pinIds: $pins);

        return response()->json([
            'pins' => $this->v2SidebarPinService->getPinIds(userType: V2SidebarPinService::TYPE_ADMIN, userId: $userId),
        ]);
    }
}
