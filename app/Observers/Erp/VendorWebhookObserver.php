<?php

namespace App\Observers\Erp;

use App\Models\Seller;
use App\Services\Erp\ErpResourceTransformer;
use App\Traits\DispatchesErpWebhooks;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class VendorWebhookObserver
{
    use DispatchesErpWebhooks;

    public function created(Seller $seller): void
    {
        $this->dispatchErpWebhook(event: 'vendor.created', payloadResolver: fn () => ErpResourceTransformer::vendor($seller->loadMissing('shop')), changedAt: $this->resolveChangedAt(seller: $seller));
    }

    public function updated(Seller $seller): void
    {
        if (array_keys($seller->getChanges()) === ['remember_token']) {
            return;
        }

        $this->dispatchErpWebhook(event: 'vendor.updated', payloadResolver: fn () => ErpResourceTransformer::vendor($seller->loadMissing('shop')), changedAt: $this->resolveChangedAt(seller: $seller));
    }

    private function resolveChangedAt(Seller $seller): ?CarbonInterface
    {
        $changedAt = $seller->updated_at;

        if ($changedAt instanceof CarbonInterface || $changedAt === null) {
            return $changedAt;
        }

        return Carbon::parse((string) $changedAt);
    }
}
