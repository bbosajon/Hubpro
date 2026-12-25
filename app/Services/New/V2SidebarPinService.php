<?php

namespace App\Services\New;

use App\Models\V2SidebarPin;
use App\Services\BaseService;
use Illuminate\Support\Facades\DB;

class V2SidebarPinService extends BaseService
{
    public const TYPE_ADMIN = V2SidebarPin::TYPE_ADMIN;

    public const TYPE_SELLER = V2SidebarPin::TYPE_SELLER;

    public function __construct(V2SidebarPin $v2SidebarPin)
    {
        parent::__construct($v2SidebarPin);
    }

    /** @return array<int, string> */
    public function getPinIds(string $userType, int $userId): array
    {
        return $this->query()
            ->where('user_type', $userType)
            ->where('user_id', $userId)
            ->orderBy('id')
            ->pluck('pin_id')
            ->all();
    }

    public function addPin(string $userType, int $userId, string $pinId): void
    {
        $this->query()->firstOrCreate(['user_type' => $userType, 'user_id' => $userId, 'pin_id' => $pinId]);
    }

    public function deleteBy(array $params): int
    {
        return $this->applyFilters($this->query(), $params)->delete();
    }

    /** @param  array<int, string>  $pinIds */
    public function replacePinIds(string $userType, int $userId, array $pinIds): void
    {
        DB::transaction(function () use ($userType, $userId, $pinIds): void {
            $this->query()->where('user_type', $userType)->where('user_id', $userId)->delete();

            foreach ($pinIds as $pinId) {
                $this->query()->create(['user_type' => $userType, 'user_id' => $userId, 'pin_id' => $pinId]);
            }
        });
    }
}
