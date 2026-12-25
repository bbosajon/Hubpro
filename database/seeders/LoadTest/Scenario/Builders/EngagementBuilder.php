<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Enums\UserType;
use App\Services\New\ProductService;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Vocabulary;

class EngagementBuilder extends Builder
{
    private const RATING_WEIGHTS = [5 => 45, 4 => 27, 3 => 14, 2 => 7, 1 => 7];

    private const TARGET_PRODUCT_REVIEWS_SHARE = 0.5;

    private const DELIVERY_MAN_REVIEW_SHARE = 0.15;

    private const TICKET_TYPES = ['Website Problem', 'Partner request', 'Complaint', 'Info inquiry'];

    private const TICKET_PRIORITY_WEIGHTS = ['low' => 45, 'medium' => 30, 'High' => 18, 'Urgent' => 7];

    private const TICKET_STATUS_WEIGHTS = ['open' => 35, 'pending' => 15, 'close' => 50];

    private const CONVERSATION_KIND_WEIGHTS = ['customer_seller' => 60, 'customer_admin' => 15, 'delivery_admin' => 10, 'delivery_customer' => 10, 'seller_admin' => 5];

    private const PANEL_SEARCH_PAGES = [
        ['title' => 'Order list', 'route_uri' => 'admin/orders/list/all'],
        ['title' => 'Product list', 'route_uri' => 'admin/products/list/in-house'],
        ['title' => 'Customer list', 'route_uri' => 'admin/customer/list'],
        ['title' => 'Vendor list', 'route_uri' => 'admin/vendors/vendor-list'],
        ['title' => 'Refund requests', 'route_uri' => 'admin/refund-section/refund/list/pending'],
        ['title' => 'Earning report', 'route_uri' => 'admin/report/earning'],
    ];

    private const RECENT_VIEW_DAYS = 90;

    private const PRODUCT_VIEW_DAYS = 120;

    private const CUSTOMER_SEARCH_DAYS = 180;

    private const NOTIFICATION_SEEN_HOURS = 720;

    private array $productSampler = [];

    private array $joinTimes = [];

    public function name(): string
    {
        return 'engagement';
    }

    public function primaryTable(): string
    {
        return 'wishlists';
    }

    public function tables(): array
    {
        return ['reviews', 'review_replies', 'wishlists', 'product_compares', 'product_recent_views', 'product_views', 'customer_searches', 'recent_searches', 'shop_followers', 'shop_recent_views', 'chattings', 'support_tickets', 'support_ticket_convs', 'notifications', 'notification_seens', 'contacts'];
    }

    public function plannedRowCount(): int
    {
        return (int) (($this->volume->count('retail_orders') + $this->volume->count('wholesale_orders')) * 0.8 + $this->volume->count('wishlists') + $this->volume->count('product_recent_views') + $this->volume->count('product_views') + $this->volume->count('customer_searches') + $this->volume->count('chat_conversations') * 7 + $this->volume->count('support_tickets') * 4 + $this->volume->count('notification_seens'));
    }

    public function build(): void
    {
        $products = [];

        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $businessModule) {
            foreach ($this->registry->sellableProducts($businessModule) as $product) {
                $products[] = ['id' => $product['id'], 'business_module' => $product['business_module'], 'added_by' => $product['added_by'], 'user_id' => $product['user_id'], 'created_at' => $product['created_at']];
            }

            $this->registry->forgetSellableProducts($businessModule);
        }

        shuffle($products);
        $this->productSampler = ['products' => $products, 'zipf' => $this->random->zipf(max(count($products), 1), 1.0)];
        $this->joinTimes = $this->registry->customerJoinTimes();

        $this->buildMissingSteps();
        $this->productSampler = [];
        $this->joinTimes = [];
    }

    protected function steps(): array
    {
        return [
            'reviews' => fn () => $this->buildReviews(),
            'wishlists' => fn () => $this->buildCustomerProductPairs(table: 'wishlists', customerColumn: 'customer_id', count: $this->volume->count('wishlists')),
            'product_compares' => fn () => $this->buildCustomerProductPairs(table: 'product_compares', customerColumn: 'user_id', count: $this->volume->count('product_compares')),
            'product_recent_views' => fn () => $this->buildRecentViews(),
            'product_views' => fn () => $this->buildProductViews(),
            'customer_searches' => fn () => $this->buildCustomerSearches(),
            'recent_searches' => fn () => $this->buildPanelSearches(),
            'shop_followers' => fn () => $this->buildShopPairs(table: 'shop_followers', count: $this->volume->count('shop_followers')),
            'shop_recent_views' => fn () => $this->buildShopPairs(table: 'shop_recent_views', count: $this->volume->count('shop_recent_views')),
            'chattings' => fn () => $this->buildConversations(),
            'support_tickets' => fn () => $this->buildSupportTickets(),
            'notifications' => fn () => $this->buildNotifications(),
            'contacts' => fn () => $this->buildContactMessages(),
        ];
    }

    private function getCustomerJoinedAt(int $customerId): int
    {
        return $this->joinTimes[$customerId] ?? $this->timeline->startOfHistory();
    }

    private function buildContactMessages(): void
    {
        $subjects = ['Order not delivered yet', 'Question about a refund', 'Wholesale pricing enquiry', 'Account access problem', 'Become a vendor', 'Auction payment question'];

        for ($index = 0; $index < $this->volume->count('contact_messages'); $index++) {
            $firstName = $this->firstName();
            $isReplied = $this->random->chance(0.4);
            $sentAt = $this->timeline->moment();

            $this->writer->add('contacts', [
                'name' => $firstName.' '.$this->lastName(),
                'email' => strtolower($firstName).'.contact'.$index.'@loadtest.test',
                'mobile_number' => '+8801'.$this->random->int(300000000, 999999999),
                'subject' => $this->random->pick($subjects),
                'message' => 'Hello, I need help with my recent activity on the marketplace. Please get back to me.',
                'seen' => $isReplied || $this->random->chance(0.5) ? 1 : 0,
                'feedback' => $isReplied ? 'Resolved' : null,
                'reply' => $isReplied ? $this->json(['subject' => 'Re: support request', 'body' => 'Thanks for reaching out. Our team has resolved your request.']) : null,
                ...$this->timestamps($sentAt),
            ]);
        }
    }

    private function pickProduct(): array
    {
        return $this->productSampler['products'][$this->productSampler['zipf']->sample()];
    }

    private function buildReviews(): void
    {
        $lines = $this->registry->deliveredOrderLines();
        $reviewedOrders = [];
        $sellerByProduct = [];

        foreach ($this->productSampler['products'] as $product) {
            $sellerByProduct[$product['id']] = $product['added_by'] === ProductService::ADDED_BY_ADMIN ? null : $product['user_id'];
        }

        foreach ($lines as $line) {
            $reviewedAt = $this->timeline->plusHours(strtotime((string) $line['updated_at']), 24, 240);

            if ($this->random->chance(self::TARGET_PRODUCT_REVIEWS_SHARE)) {
                $rating = (int) $this->random->weighted(self::RATING_WEIGHTS);
                $reviewId = $this->addReview(productId: (int) $line['product_id'], customerId: (int) $line['customer_id'], deliveryManId: null, orderId: (int) $line['order_id'], rating: $rating, at: $reviewedAt);

                if ($this->random->chance(0.12)) {
                    $sellerId = $sellerByProduct[(int) $line['product_id']] ?? null;
                    $this->writer->add('review_replies', [
                        'review_id' => $reviewId,
                        'added_by_id' => $sellerId ?? 1,
                        'added_by' => $sellerId === null ? UserType::ADMIN : UserType::SELLER,
                        'reply_text' => 'Thank you for your feedback.',
                        ...$this->timestamps($this->timeline->plusHours($reviewedAt, 2, 72)),
                    ]);
                }
            }

            if ($line['delivery_man_id'] !== null && ! isset($reviewedOrders[$line['order_id']]) && $this->random->chance(self::DELIVERY_MAN_REVIEW_SHARE)) {
                $reviewedOrders[$line['order_id']] = true;
                $this->addReview(productId: null, customerId: (int) $line['customer_id'], deliveryManId: (int) $line['delivery_man_id'], orderId: (int) $line['order_id'], rating: (int) $this->random->weighted(self::RATING_WEIGHTS), at: $reviewedAt);
            }
        }
    }

    private function addReview(?int $productId, int $customerId, ?int $deliveryManId, int $orderId, int $rating, int $at): int
    {
        return $this->writer->add('reviews', [
            'product_id' => $productId,
            'customer_id' => $customerId,
            'delivery_man_id' => $deliveryManId,
            'order_id' => $orderId,
            'comment' => $this->random->pick(Vocabulary::REVIEW_COMMENTS[$rating]),
            'attachment' => '[]',
            'rating' => $rating,
            'status' => $this->random->chance(0.95) ? 1 : 0,
            'is_saved' => 0,
            ...$this->timestamps($at),
        ]);
    }

    private function buildCustomerProductPairs(string $table, string $customerColumn, int $count): void
    {
        $customerIds = $this->registry->customerIds();
        $pairs = [];
        $attempts = 0;

        while (count($pairs) < $count && $customerIds !== [] && $attempts++ < $count * 3) {
            $customerId = $this->random->pick($customerIds);
            $product = $this->pickProduct();

            if (isset($pairs[$customerId.':'.$product['id']])) {
                continue;
            }

            $pairs[$customerId.':'.$product['id']] = true;
            $this->writer->add($table, [$customerColumn => $customerId, 'product_id' => $product['id'], ...$this->timestamps($this->timeline->momentAfter(max($this->getCustomerJoinedAt($customerId), $product['created_at'])))]);
        }
    }

    private function buildRecentViews(): void
    {
        $customerIds = $this->registry->customerIds();

        for ($index = 0; $index < $this->volume->count('product_recent_views') && $customerIds !== []; $index++) {
            $product = $this->pickProduct();
            $userId = $this->random->pick($customerIds);
            $this->writer->add('product_recent_views', [
                'product_id' => $product['id'],
                'business_module' => $product['business_module'],
                'user_id' => $userId,
                ...$this->timestamps($this->timeline->recentMomentAfter(earliest: max($this->getCustomerJoinedAt($userId), $product['created_at']), withinDays: self::RECENT_VIEW_DAYS)),
            ]);
        }
    }

    private function buildProductViews(): void
    {
        $customerIds = $this->registry->customerIds();
        $guestIds = $this->registry->guestIds();
        $seen = [];
        $target = $this->volume->count('product_views');
        $attempts = 0;

        while (count($seen) < $target && $customerIds !== [] && $attempts++ < $target * 3) {
            $isGuest = $guestIds !== [] && $this->random->chance(0.3);
            $viewerId = $isGuest ? $this->random->pick($guestIds) : $this->random->pick($customerIds);
            $product = $this->pickProduct();
            $key = ($isGuest ? 'g' : 'c').$viewerId.':'.$product['id'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $viewedAt = $this->timeline->recentMomentAfter(earliest: max($isGuest ? 0 : $this->getCustomerJoinedAt($viewerId), $product['created_at']), withinDays: self::PRODUCT_VIEW_DAYS);
            $this->writer->add('product_views', [
                'customer_id' => $viewerId,
                'is_guest' => $isGuest ? 1 : 0,
                'product_id' => $product['id'],
                'view_count' => 1 + $this->random->skewedIndex(30, 3.0),
                'viewed_at' => $this->stamp($viewedAt),
                ...$this->timestamps($viewedAt),
            ]);
        }
    }

    private function buildCustomerSearches(): void
    {
        $customerIds = $this->registry->customerIds();
        $keywords = $this->searchKeywords();
        $seen = [];
        $target = $this->volume->count('customer_searches');
        $attempts = 0;

        while (count($seen) < $target && $customerIds !== [] && $attempts++ < $target * 3) {
            $customerId = $this->random->pick($customerIds);
            $keyword = $keywords[$this->random->skewedIndex(count($keywords), 2.0)];

            if (isset($seen[$customerId.':'.$keyword])) {
                continue;
            }

            $seen[$customerId.':'.$keyword] = true;
            $searchedAt = $this->timeline->recentMomentAfter(earliest: $this->getCustomerJoinedAt($customerId), withinDays: self::CUSTOMER_SEARCH_DAYS);
            $this->writer->add('customer_searches', [
                'customer_id' => $customerId,
                'is_guest' => 0,
                'keyword' => $keyword,
                'tag_ids' => null,
                'search_count' => 1 + $this->random->skewedIndex(20, 3.0),
                'searched_at' => $this->stamp($searchedAt),
                ...$this->timestamps($searchedAt),
            ]);
        }
    }

    private function searchKeywords(): array
    {
        $keywords = [];

        foreach (Vocabulary::DEPARTMENTS as $department => $definition) {
            foreach ($definition['nouns'] as $noun => $locales) {
                $keywords[] = strtolower($noun);
                $keywords[] = strtolower($this->random->pick(array_keys(Vocabulary::ADJECTIVES)).' '.$noun);
                $keywords[] = strtolower($this->random->pick(Vocabulary::SEARCH_EXTRAS).' '.$noun);

                foreach ($locales as $localName) {
                    $keywords[] = $localName;
                }
            }
        }

        shuffle($keywords);

        return $keywords;
    }

    private function buildPanelSearches(): void
    {
        $sellerIds = $this->registry->allSellerIds();
        $adminIds = $this->registry->adminIds();
        $keywords = $this->searchKeywords();
        $target = $this->volume->count('recent_searches');
        $seen = array_fill_keys($this->connection()->table('recent_searches')->get(['user_type', 'user_id', 'route_uri'])->map(static fn (object $row): string => $row->user_type.':'.$row->user_id.':'.$row->route_uri)->all(), true);
        $written = 0;
        $attempts = 0;

        while ($written < $target && $attempts++ < $target * 3) {
            $isAdmin = $this->random->chance(0.4) || $sellerIds === [];
            $page = $this->random->pick(self::PANEL_SEARCH_PAGES);
            $route = $isAdmin ? $page['route_uri'] : str_replace('admin/', 'vendor/', $page['route_uri']);
            $userId = $isAdmin ? $this->random->pick($adminIds) : $this->random->pick($sellerIds);
            $userType = $isAdmin ? UserType::ADMIN : UserType::SELLER;
            $searchedAt = $this->timeline->daysAgo($this->random->int(0, 90));

            if (isset($seen[$userType.':'.$userId.':'.$route])) {
                continue;
            }

            $seen[$userType.':'.$userId.':'.$route] = true;
            $written++;
            $this->writer->add('recent_searches', [
                'user_id' => $userId,
                'user_type' => $userType,
                'business_module' => $this->random->chance(0.75) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'title' => $page['title'],
                'route_uri' => $route,
                'route_full_url' => '/'.$route,
                'keyword' => $this->random->pick($keywords),
                'response' => '[]',
                ...$this->timestamps($searchedAt),
            ]);
        }
    }

    private function buildShopPairs(string $table, int $count): void
    {
        $customerIds = $this->registry->customerIds();
        $sellers = $this->registry->approvedSellers();
        $seen = [];
        $attempts = 0;

        if ($sellers === []) {
            return;
        }

        while (count($seen) < $count && $customerIds !== [] && $attempts++ < $count * 3) {
            $userId = $this->random->pick($customerIds);
            $seller = $sellers[$this->random->skewedIndex(count($sellers), 2.5)];

            if (isset($seen[$userId.':'.$seller['shop_id']])) {
                continue;
            }

            $seen[$userId.':'.$seller['shop_id']] = true;
            $this->writer->add($table, ['shop_id' => $seller['shop_id'], 'user_id' => $userId, ...$this->timestamps($this->timeline->momentAfter(max($this->getCustomerJoinedAt($userId), $seller['created_at'])))]);
        }
    }

    private function buildConversations(): void
    {
        $customerIds = $this->registry->customerIds();
        $sellers = $this->registry->approvedSellers();

        if ($customerIds === [] || $sellers === []) {
            return;
        }

        $kinds = [];

        for ($index = 0; $index < $this->volume->count('chat_conversations'); $index++) {
            $kinds[] = (string) $this->random->weighted(self::CONVERSATION_KIND_WEIGHTS);
        }

        $deliveryOrders = $this->registry->customerDeliveryOrders(count: count(array_keys($kinds, 'delivery_customer', true)), random: $this->random);
        $deliveryManJoinTimes = $this->registry->deliveryManJoinTimes();
        $deliveryManIds = array_keys($deliveryManJoinTimes);

        foreach ($kinds as $kind) {
            $conversation = match ($kind) {
                'delivery_customer' => $this->planDeliveryCustomerConversation(array_pop($deliveryOrders)),
                'delivery_admin' => $this->planDeliveryAdminConversation(deliveryManIds: $deliveryManIds, deliveryManJoinTimes: $deliveryManJoinTimes),
                default => $this->planPartyConversation(kind: $kind, customerId: $this->random->pick($customerIds), seller: $sellers[$this->random->skewedIndex(count($sellers), 2.0)]),
            };

            if ($conversation !== null) {
                $this->buildConversation(participants: $conversation['participants'], kind: $kind, startedAt: $conversation['started_at']);
            }
        }
    }

    private function planPartyConversation(string $kind, int $customerId, array $seller): array
    {
        $hasCustomer = in_array($kind, ['customer_seller', 'customer_admin'], true);
        $hasSeller = in_array($kind, ['customer_seller', 'seller_admin'], true);
        $earliest = max($hasCustomer ? $this->getCustomerJoinedAt($customerId) : 0, $hasSeller ? $seller['created_at'] : 0);

        return [
            'participants' => [
                'user_id' => $hasCustomer ? $customerId : null,
                'seller_id' => $hasSeller ? $seller['id'] : null,
                'admin_id' => $kind === 'customer_seller' ? null : 0,
                'delivery_man_id' => null,
                'shop_id' => $kind === 'customer_seller' ? $seller['shop_id'] : null,
            ],
            'started_at' => $this->timeline->momentAfter($earliest),
        ];
    }

    private function planDeliveryCustomerConversation(?array $order): ?array
    {
        if ($order === null) {
            return null;
        }

        return [
            'participants' => ['user_id' => $order['customer_id'], 'seller_id' => null, 'admin_id' => null, 'delivery_man_id' => $order['delivery_man_id'], 'shop_id' => null],
            'started_at' => $this->timeline->between($order['placed_at'], max($order['placed_at'], $order['updated_at'])),
        ];
    }

    private function planDeliveryAdminConversation(array $deliveryManIds, array $deliveryManJoinTimes): ?array
    {
        if ($deliveryManIds === []) {
            return null;
        }

        $deliveryManId = (int) $this->random->pick($deliveryManIds);

        return [
            'participants' => ['user_id' => null, 'seller_id' => null, 'admin_id' => 0, 'delivery_man_id' => $deliveryManId, 'shop_id' => null],
            'started_at' => $this->timeline->momentAfter($deliveryManJoinTimes[$deliveryManId]),
        ];
    }

    private function buildConversation(array $participants, string $kind, int $startedAt): void
    {
        $at = $startedAt;
        [$firstParty, $secondParty] = explode('_', $kind);

        for ($message = 0, $messages = $this->random->int(4, 10); $message < $messages; $message++) {
            $sender = $message % 2 === 0 ? $firstParty : $secondParty;
            $isLatest = $message === $messages - 1;

            $this->writer->add('chattings', [
                'business_module' => BusinessModule::RETAIL,
                ...array_diff_key($participants, ['shop_id' => true]),
                'message' => $this->random->pick(Vocabulary::CHAT_LINES),
                'attachment' => '[]',
                'sent_by_customer' => $sender === 'customer' ? 1 : 0,
                'sent_by_seller' => $sender === 'seller' ? 1 : 0,
                'sent_by_admin' => $sender === 'admin' ? 1 : 0,
                'sent_by_delivery_man' => $sender === 'delivery' ? 1 : 0,
                'seen_by_customer' => $isLatest && $sender !== 'customer' ? 0 : 1,
                'seen_by_seller' => $isLatest && $sender !== 'seller' ? 0 : 1,
                'seen_by_admin' => $isLatest && $sender !== 'admin' ? 0 : 1,
                'seen_by_delivery_man' => $isLatest && $sender !== 'delivery' ? 0 : 1,
                'status' => 1,
                'notification_receiver' => str_replace('delivery', UserType::DELIVERY_MAN, $sender === $firstParty ? $secondParty : $firstParty),
                'seen_notification' => $isLatest ? 0 : 1,
                ...$this->timestamps($at),
                'shop_id' => $participants['shop_id'],
            ]);
            $at = $this->timeline->plusHours($at, 0, 6);
        }
    }

    private function buildSupportTickets(): void
    {
        $customerIds = $this->registry->customerIds();

        for ($index = 0; $index < $this->volume->count('support_tickets') && $customerIds !== []; $index++) {
            $customerId = $this->random->pick($customerIds);
            $openedAt = $this->timeline->momentAfter($this->getCustomerJoinedAt($customerId));
            $ticketId = $this->writer->add('support_tickets', [
                'business_module' => $this->random->chance(0.8) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'customer_id' => $customerId,
                'subject' => $this->random->pick(Vocabulary::TICKET_SUBJECTS),
                'type' => $this->random->pick(self::TICKET_TYPES),
                'priority' => $this->random->weighted(self::TICKET_PRIORITY_WEIGHTS),
                'description' => 'I need help with my recent order. Please check and update me.',
                'attachment' => '[]',
                'reply' => null,
                'status' => $this->random->weighted(self::TICKET_STATUS_WEIGHTS),
                ...$this->timestamps($openedAt),
            ]);

            $at = $openedAt;

            for ($position = 0, $replies = $this->random->int(1, 6); $position < $replies; $position++) {
                $isCustomer = $position % 2 === 0;
                $this->writer->add('support_ticket_convs', [
                    'support_ticket_id' => $ticketId,
                    'admin_id' => $isCustomer ? null : 1,
                    'customer_message' => $isCustomer ? $this->random->pick(Vocabulary::CHAT_LINES) : null,
                    'attachment' => '[]',
                    'admin_message' => $isCustomer ? null : 'We are looking into it and will update you shortly.',
                    'position' => $position,
                    ...$this->timestamps($at),
                ]);
                $at = $this->timeline->plusHours($at, 1, 24);
            }
        }
    }

    private function buildNotifications(): void
    {
        $customerNotifications = [];

        for ($index = 0; $index < $this->volume->count('notifications'); $index++) {
            $audience = (string) $this->random->weighted(['customer' => 70, 'seller' => 20, 'delivery_man' => 10]);
            $sentAt = $this->timeline->moment();
            $id = $this->writer->add('notifications', [
                'sent_by' => 'admin',
                'sent_to' => $audience,
                'business_module' => $this->random->chance(0.8) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'title' => $this->random->pick(['Weekend sale is live', 'New arrivals this week', 'Your favourite brands are on offer', 'Free delivery today', 'Policy update']),
                'description' => 'Open the app to see the latest offers picked for you.',
                'notification_count' => $this->random->int(1, 5),
                'image' => $this->images->pick(ImagePool::NOTIFICATION),
                'status' => 1,
                ...$this->timestamps($sentAt),
            ]);

            if ($audience === 'customer') {
                $customerNotifications[] = ['id' => $id, 'sent_at' => $sentAt];
            }
        }

        $this->buildNotificationSeens($customerNotifications);
    }

    private function buildNotificationSeens(array $customerNotifications): void
    {
        $customerIds = $this->registry->customerIds();
        $target = $this->volume->count('notification_seens');
        $seen = [];
        $attempts = 0;

        while (count($seen) < $target && $customerNotifications !== [] && $customerIds !== [] && $attempts++ < $target * 3) {
            $userId = $this->random->pick($customerIds);
            $notification = $this->random->pick($customerNotifications);

            if (isset($seen[$userId.':'.$notification['id']])) {
                continue;
            }

            $seen[$userId.':'.$notification['id']] = true;
            $this->writer->add('notification_seens', [
                'seller_id' => null,
                'user_id' => $userId,
                'notification_id' => $notification['id'],
                ...$this->timestamps($this->timeline->plusHours(max($notification['sent_at'], $this->getCustomerJoinedAt($userId)), 0, self::NOTIFICATION_SEEN_HOURS)),
            ]);
        }
    }
}
