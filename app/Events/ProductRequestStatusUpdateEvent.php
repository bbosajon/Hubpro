<?php

namespace App\Events;

use App\Enums\BusinessModule;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ProductRequestStatusUpdateEvent
{
    use Dispatchable, SerializesModels;

    public string $businessModule = BusinessModule::RETAIL;

    public ?int $productId = null;

    public function __construct(
        public string $key,
        public string $type,
        public string $lang,
        public string $fcmToken,
        ?string $businessModule = null,
        ?int $productId = null,
    ) {
        $this->businessModule = $businessModule ?? BusinessModule::RETAIL;
        $this->productId = $productId;
    }

    public function businessModule(): string
    {
        return $this->businessModule;
    }
}
