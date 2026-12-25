<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Services\New\OrderService;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Vocabulary;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\ValueObjects\CourierOwner;

class ModuleBuilder extends Builder
{
    public const BLOG_TYPE = 'Modules\Blog\app\Models\Blog';

    private const COURIER_PROVIDERS = ['pathao', 'steadfast', 'redx'];

    private const ADDRESS_CACHING_PROVIDER = 'garuda_express';

    private const COURIER_ENVIRONMENTS = ['live' => 80, 'sandbox' => 20];

    private const COURIER_PATH = [ShipmentStatus::Pending, ShipmentStatus::PickedUp, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery];

    private const BLOG_TOPICS = ['How to choose', 'Top ten', 'Buying guide for', 'Care tips for', 'Why everyone loves', 'Budget picks:'];

    private const BLOG_ID_OFFSET = 200000;

    private const MIN_COURIER_FEE = 2.0;

    private const MAX_COURIER_FEE = 8.0;

    public function name(): string
    {
        return 'modules';
    }

    public function primaryTable(): string
    {
        return 'ai_chat_sessions';
    }

    public function tables(): array
    {
        return ['courier_shipments', 'courier_tracking_events', 'courier_webhook_logs', 'courier_provider_addresses', 'ai_chat_sessions', 'ai_chat_messages', 'blog_categories', 'blogs', 'blog_translations', 'blog_seos'];
    }

    public function plannedRowCount(): int
    {
        return $this->volume->count('courier_shipments') * 4 + $this->volume->count('courier_webhook_logs') + $this->volume->count('ai_chat_sessions') * 7 + $this->volume->count('blogs') * 9;
    }

    public function build(): void
    {
        $this->buildMissingSteps();
    }

    protected function steps(): array
    {
        return [
            'courier_shipments' => fn () => $this->buildCourierShipments(),
            'courier_provider_addresses' => fn () => $this->buildCourierProviderAddresses(),
            'ai_chat_sessions' => fn () => $this->buildAiSessions(),
            'blog_categories' => fn () => $this->buildBlogs(),
        ];
    }

    private function buildCourierShipments(): void
    {
        $orders = $this->registry->ordersByIds($this->registry->sampleCourierEligibleOrderIds(count: $this->volume->count('courier_shipments'), random: $this->random));
        $consignments = [];

        foreach ($orders as $order) {
            $status = $this->shipmentStatus((string) $order['order_status']);
            $provider = $this->random->pick(self::COURIER_PROVIDERS);
            $consignmentId = strtoupper(substr($provider, 0, 2)).date('dmy', strtotime((string) $order['created_at'])).$this->random->token(6);
            $isCash = $order['payment_method'] === OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY;
            $createdAt = strtotime((string) $order['created_at']) + 86400;
            $shipmentId = $this->writer->add('courier_shipments', [
                'owner_type' => $order['seller_is'] === OrderService::SELLER_IS_ADMIN ? CourierOwner::TYPE_PLATFORM : CourierOwner::TYPE_VENDOR,
                'owner_id' => $order['seller_is'] === OrderService::SELLER_IS_ADMIN ? 0 : (int) $order['seller_id'],
                'business_module' => $order['business_module'],
                'provider' => $provider,
                'consignment_id' => $consignmentId,
                'host_order_reference' => (string) $order['id'],
                'tracking_code' => $consignmentId,
                'status' => $status->value,
                'superseded_at' => null,
                'manual_cancel_required_at' => null,
                'delivery_fee' => $this->getCourierDeliveryFee((float) $order['shipping_cost']),
                'cod_amount' => $isCash ? $order['order_amount'] : 0,
                'cod_remitted_amount' => $isCash && $status === ShipmentStatus::Delivered ? $order['order_amount'] : null,
                'cod_remitted_at' => $isCash && $status === ShipmentStatus::Delivered ? $order['updated_at'] : null,
                'payload' => $this->json(['consignment_id' => $consignmentId, 'merchant_order_id' => (string) $order['id'], 'order_status' => ucfirst($status->value)]),
                'dispatch_details' => $this->json(['weight' => $this->random->int(1, 5), 'quantity' => $this->random->int(1, 4), 'cod_amount' => $isCash ? (float) $order['order_amount'] : 0, 'order_value' => (float) $order['order_amount']]),
                ...$this->timestamps($createdAt, strtotime((string) $order['updated_at'])),
            ]);

            $this->buildTrackingEvents(shipmentId: $shipmentId, finalStatus: $status, startedAt: $createdAt);
            $consignments[] = ['provider' => $provider, 'consignment_id' => $consignmentId, 'status' => $status->value, 'at' => $createdAt];
        }

        foreach ($this->random->pickMany($consignments, $this->volume->count('courier_webhook_logs')) as $consignment) {
            $this->writer->add('courier_webhook_logs', [
                'provider' => $consignment['provider'],
                'consignment_id' => $consignment['consignment_id'],
                'verified' => $this->random->chance(0.97) ? 1 : 0,
                'headers' => $this->json(['content-type' => 'application/json']),
                'payload' => $this->json(['consignment_id' => $consignment['consignment_id'], 'status' => $consignment['status']]),
                ...$this->timestamps($this->timeline->plusHours($consignment['at'], 4, 96)),
            ]);
        }
    }

    private function getCourierDeliveryFee(float $orderShippingCost): float
    {
        $fee = $orderShippingCost > 0 ? $orderShippingCost * $this->random->float(0.6, 0.95) : $this->random->float(self::MIN_COURIER_FEE, self::MAX_COURIER_FEE);

        return $this->money(max($fee, self::MIN_COURIER_FEE));
    }

    private function buildCourierProviderAddresses(): void
    {
        $vendorIds = array_column($this->registry->approvedSellers(), 'id');

        for ($index = 0; $index < $this->volume->count('courier_provider_addresses'); $index++) {
            $isPlatform = $vendorIds === [] || $this->random->chance(0.3);
            $city = $this->city();
            $payload = ['name' => $this->firstName().' '.$this->lastName(), 'phone' => '+8801'.$this->random->int(300000000, 999999999), 'address' => $this->streetAddress(), 'city' => $city['city'], 'zip' => $city['zip']];

            $this->writer->add('courier_provider_addresses', [
                'owner_type' => $isPlatform ? CourierOwner::TYPE_PLATFORM : CourierOwner::TYPE_VENDOR,
                'owner_id' => $isPlatform ? 0 : $this->random->pick($vendorIds),
                'business_module' => $this->random->chance(0.75) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'provider' => self::ADDRESS_CACHING_PROVIDER,
                'environment' => (string) $this->random->weighted(self::COURIER_ENVIRONMENTS),
                'address_hash' => hash('sha256', $index.'|'.$this->json($payload)),
                'remote_address_id' => 'GE'.strtoupper($this->random->token(10)),
                'payload' => $this->json($payload),
                ...$this->timestamps($this->timeline->moment()),
            ]);
        }
    }

    private function shipmentStatus(string $orderStatus): ShipmentStatus
    {
        return match ($orderStatus) {
            OrderBuilder::STATUS_DELIVERED => ShipmentStatus::Delivered,
            OrderBuilder::STATUS_RETURNED => ShipmentStatus::Returned,
            OrderBuilder::STATUS_FAILED => ShipmentStatus::Failed,
            default => ShipmentStatus::OutForDelivery,
        };
    }

    private function buildTrackingEvents(int $shipmentId, ShipmentStatus $finalStatus, int $startedAt): void
    {
        $at = $startedAt;
        $steps = in_array($finalStatus, self::COURIER_PATH, true) ? array_slice(self::COURIER_PATH, 0, array_search($finalStatus, self::COURIER_PATH, true) + 1) : [...self::COURIER_PATH, $finalStatus];

        foreach ($steps as $step) {
            $this->writer->add('courier_tracking_events', [
                'courier_shipment_id' => $shipmentId,
                'status' => $step->value,
                'location' => $this->random->pick(Vocabulary::CITIES)['city'].' hub',
                'description' => ucfirst(str_replace('_', ' ', $step->value)),
                'occurred_at' => $this->stamp($at),
                'payload' => null,
                ...$this->timestamps($at),
            ]);
            $at = $this->timeline->plusHours($at, 3, 30);
        }
    }

    private function buildAiSessions(): void
    {
        $customerIds = $this->registry->customerIds();
        $guestIds = $this->registry->guestIds();

        for ($index = 0; $index < $this->volume->count('ai_chat_sessions') && $customerIds !== []; $index++) {
            $isGuest = $guestIds !== [] && $this->random->chance(0.3);
            $startedAt = $this->timeline->daysAgo($this->random->int(0, 180));
            $prompt = $this->random->pick(Vocabulary::AI_PROMPTS);
            $sessionId = $this->writer->add('ai_chat_sessions', [
                'customer_id' => $isGuest ? null : $this->random->pick($customerIds),
                'guest_id' => $isGuest ? (string) $this->random->pick($guestIds) : null,
                'business_module' => $this->random->chance(0.85) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'title' => $prompt,
                'locale' => $this->random->weighted(['en' => 75, 'bn' => 12, 'ar' => 8, 'hi' => 5]),
                'context' => null,
                'last_activity_at' => $this->stamp($startedAt + 600),
                ...$this->timestamps($startedAt, $startedAt + 600),
            ]);

            $at = $startedAt;

            for ($turn = 0, $turns = $this->random->int(1, 4); $turn < $turns; $turn++) {
                $this->writer->add('ai_chat_messages', ['session_id' => $sessionId, 'role' => 'user', 'content' => $turn === 0 ? $prompt : $this->random->pick(Vocabulary::AI_PROMPTS), 'meta' => null, ...$this->timestamps($at)]);
                $this->writer->add('ai_chat_messages', ['session_id' => $sessionId, 'role' => 'assistant', 'content' => 'Here are a few products that match what you asked for.', 'meta' => $this->json(['product_count' => $this->random->int(0, 6)]), ...$this->timestamps($at + 4)]);
                $at += $this->random->int(20, 180);
            }
        }
    }

    private function buildBlogs(): void
    {
        $categoryIds = [];

        for ($index = 0; $index < $this->volume->count('blog_categories'); $index++) {
            $name = Vocabulary::departmentNames()[$index % count(Vocabulary::departmentNames())].' Stories '.($index + 1);
            $id = $this->writer->nextId('blog_categories');
            $categoryIds[] = $this->writer->add('blog_categories', ['id' => $id, 'name' => $name, 'slug' => $this->slugify($name, $id), 'status' => 1, 'click_count' => $this->random->int(0, 5000), ...$this->timestamps($this->timeline->startOfHistory())]);
        }

        for ($index = 0; $index < $this->volume->count('blogs'); $index++) {
            $department = $this->random->pick(Vocabulary::departmentNames());
            $noun = $this->random->pick(Vocabulary::nounsOf($department));
            $title = $this->random->pick(self::BLOG_TOPICS).' '.strtolower($noun).' '.($index + 1);
            $publishedAt = $this->timeline->moment();
            $id = $this->writer->nextId('blogs');
            $isPublished = $this->random->chance(0.85);
            $description = '<p>'.$title.'.</p><p>'.implode(' ', $this->random->pickMany(Vocabulary::FEATURE_PHRASES, 4)).'</p>';
            $image = $this->images->pick(ImagePool::PRODUCT);

            $this->writer->add('blogs', [
                'id' => $id,
                'slug' => $this->slugify($title, $id),
                'readable_id' => (string) (self::BLOG_ID_OFFSET + $id),
                'category_id' => $this->random->pick($categoryIds),
                'writer' => $this->firstName().' '.$this->lastName(),
                'title' => $title,
                'description' => $description,
                'image' => $image,
                'image_storage_type' => self::STORAGE_PUBLIC,
                'draft_image' => null,
                'draft_image_storage_type' => self::STORAGE_PUBLIC,
                'publish_date' => $this->stamp($publishedAt),
                'is_published' => $isPublished ? 1 : 0,
                'status' => $isPublished ? 1 : 0,
                'is_draft' => $isPublished ? 0 : 1,
                'draft_data' => null,
                'click_count' => $this->random->skewedIndex(20000, 3.0),
                ...$this->timestamps($publishedAt),
            ]);

            $this->buildBlogTranslations(blogId: $id, title: $title, description: $description, department: $department, noun: $noun);
            $this->writer->add('blog_seos', [
                'blog_id' => $id,
                'title' => $title,
                'description' => strip_tags($description),
                'index' => '',
                'no_follow' => '',
                'no_image_index' => '',
                'no_archive' => '',
                'no_snippet' => '0',
                'max_snippet' => '0',
                'max_snippet_value' => '-1',
                'max_video_preview' => '0',
                'max_video_preview_value' => '-1',
                'max_image_preview' => '0',
                'max_image_preview_value' => 'large',
                'image' => $image,
                ...$this->timestamps($publishedAt),
            ]);
        }
    }

    private function buildBlogTranslations(int $blogId, string $title, string $description, string $department, string $noun): void
    {
        $values = ['en' => ['title' => $title, 'description' => $description]];

        foreach (Vocabulary::LOCALES as $locale) {
            $localTitle = Vocabulary::translateNoun($department, $noun, $locale).' - '.Vocabulary::translateDepartment($department, $locale);
            $values[$locale] = ['title' => $localTitle, 'description' => '<p>'.$localTitle.'</p>'];
        }

        foreach ($values as $locale => $fields) {
            foreach ($fields as $key => $value) {
                $this->writer->add('blog_translations', [
                    'translation_type' => self::BLOG_TYPE,
                    'translation_id' => $blogId,
                    'locale' => $locale,
                    'key' => $key,
                    'value' => $value,
                    'is_draft' => 0,
                    ...$this->timestamps($this->timeline->now()),
                ]);
            }
        }
    }
}
