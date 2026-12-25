<?php

namespace App\View\Composers\Vendor;

use App\Services\New\V2SidebarPinService;
use Illuminate\View\View;

class SidebarPinComposer
{
    /** @var array<int, string>|null */
    private ?array $pinIds = null;

    public function __construct(private readonly V2SidebarPinService $v2SidebarPinService) {}

    public function compose(View $view): void
    {
        $view->with('v2InitialPins', $this->pinIds ??= $this->resolvePinIds());
    }

    /** @return array<int, string> */
    private function resolvePinIds(): array
    {
        $user = auth('seller')->user();

        return $user === null ? [] : $this->v2SidebarPinService->getPinIds(
            userType: V2SidebarPinService::TYPE_SELLER,
            userId: (int) $user->id,
        );
    }
}
