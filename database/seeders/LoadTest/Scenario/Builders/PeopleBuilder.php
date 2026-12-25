<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Enums\VendorStatus;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Vocabulary;

class PeopleBuilder extends Builder
{
    private const SELLER_STATUS_WEIGHTS = [VendorStatus::APPROVED => 85, VendorStatus::PENDING => 8, VendorStatus::SUSPENDED => 4, VendorStatus::REJECTED => 3];

    private const ADDRESS_COUNT_WEIGHTS = [1 => 55, 2 => 35, 3 => 10];

    private const APP_LANGUAGE_WEIGHTS = ['en' => 70, 'bn' => 15, 'ar' => 10, 'hi' => 5];

    private const ADDRESS_TYPES = ['home', 'office', 'others'];

    private const REFERRAL_SHARE = 0.06;

    private const SELLER_ONBOARDING_DAYS = 540;

    private const VENDOR_DELIVERY_SELLER_POOL = 60;

    public function name(): string
    {
        return 'people';
    }

    public function primaryTable(): string
    {
        return 'users';
    }

    public function tables(): array
    {
        return ['admins', 'users', 'referral_customers', 'guest_users', 'shipping_addresses', 'sellers', 'shops', 'seller_wallets', 'shop_tin_documents', 'vendor_withdraw_method_infos', 'delivery_men', 'deliveryman_wallets', 'emergency_contacts', 'subscriptions'];
    }

    public function plannedRowCount(): int
    {
        $customers = $this->volume->count('customers');
        $sellers = $this->volume->count('sellers');

        return (int) ($customers * 2.6 + $this->volume->count('guests') * 1.5 + $sellers * 4.5 + ($this->volume->count('admin_delivery_men') + $this->volume->count('vendor_delivery_men')) * 2 + $this->volume->count('emergency_contacts') + $this->volume->count('newsletter_subscriptions'));
    }

    public function build(): void
    {
        $this->buildMissingSteps();
    }

    protected function steps(): array
    {
        return [
            'admins' => fn () => $this->buildAdmins(),
            'users' => fn () => $this->buildCustomers(),
            'guest_users' => fn () => $this->buildGuests(),
            'sellers' => fn () => $this->buildSellersForLaterSteps(),
            'delivery_men' => fn () => $this->buildDeliveryMen(),
            'emergency_contacts' => fn () => $this->buildEmergencyContacts(vendorIds: array_slice(array_column($this->registry->approvedSellers(), 'id'), 0, self::VENDOR_DELIVERY_SELLER_POOL)),
            'subscriptions' => fn () => $this->buildNewsletterSubscriptions(),
        ];
    }

    private function buildSellersForLaterSteps(): void
    {
        $this->buildSellers();
        $this->writer->flushAll();
        $this->registry->reset();
    }

    private function buildAdmins(): void
    {
        $roleIds = $this->connection()->table('admin_roles')->where('id', '>', 1)->pluck('id')->all() ?: [2];

        for ($index = 0; $index < $this->volume->count('admins'); $index++) {
            $id = $this->writer->nextId('admins');
            $createdAt = $this->timeline->between($this->timeline->startOfHistory(), $this->timeline->now());

            $this->writer->add('admins', [
                'id' => $id,
                'name' => $this->firstName().' '.$this->lastName(),
                'phone' => $this->phoneNumber($id, '+8801900'),
                'admin_role_id' => $this->random->pick($roleIds),
                'image' => $this->images->pick(ImagePool::ADMIN),
                'email' => 'staff'.$id.'@loadtest.test',
                'password' => $this->context->passwordHash,
                'status' => $this->random->chance(0.9) ? 1 : 0,
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function buildCustomers(): void
    {
        $customerCount = $this->volume->count('customers');
        $firstCustomerId = $this->writer->nextId('users');

        for ($index = 0; $index < $customerCount; $index++) {
            $id = $firstCustomerId + $index;
            $joinedAt = $this->timeline->moment();
            $referrerId = $index > 1000 && $this->random->chance(self::REFERRAL_SHARE) ? $this->random->int($firstCustomerId, $id - 1) : null;

            $this->writer->add('users', $this->customerRow(id: $id, joinedAt: $joinedAt, referrerId: $referrerId));
            $this->buildAddresses(customerId: $id, isGuest: false, createdAt: $joinedAt, count: (int) $this->random->weighted(self::ADDRESS_COUNT_WEIGHTS));

            if ($referrerId !== null) {
                $this->buildReferral(customerId: $id, referrerId: $referrerId, createdAt: $joinedAt);
            }
        }
    }

    private function customerRow(int $id, int $joinedAt, ?int $referrerId): array
    {
        $firstName = $this->firstName();
        $lastName = $this->lastName();
        $city = $this->city();
        $isSocialLogin = $this->random->chance(0.1);

        return [
            'id' => $id,
            'name' => $firstName.' '.$lastName,
            'f_name' => $firstName,
            'l_name' => $lastName,
            'phone' => $this->phoneNumber($id, '+8801'),
            'image' => $this->images->pick(ImagePool::CUSTOMER),
            'email' => strtolower($firstName.'.'.$lastName).'.'.$id.'@loadtest.test',
            'email_verified_at' => $this->random->chance(0.6) ? $this->stamp($joinedAt) : null,
            'password' => $this->context->passwordHash,
            'street_address' => $this->streetAddress(),
            'country' => $city['country'],
            'city' => $city['city'],
            'zip' => $city['zip'],
            'is_active' => $this->random->chance(0.97) ? 1 : 0,
            'login_medium' => $isSocialLogin ? 'google' : 'manual',
            'social_id' => $isSocialLogin ? (string) (100000000 + $id) : null,
            'is_phone_verified' => $this->random->chance(0.7) ? 1 : 0,
            'is_email_verified' => $this->random->chance(0.6) ? 1 : 0,
            'loyalty_point' => 0,
            'referral_code' => $this->random->token(10).$id,
            'referred_by' => $referrerId,
            'app_language' => $this->random->weighted(self::APP_LANGUAGE_WEIGHTS),
            ...$this->timestamps($joinedAt),
        ];
    }

    private function buildReferral(int $customerId, int $referrerId, int $createdAt): void
    {
        $hasOrdered = $this->random->chance(0.6);

        $this->writer->add('referral_customers', [
            'user_id' => $customerId,
            'refer_by' => $referrerId,
            'ref_by_earning_amount' => $hasOrdered ? $this->random->int(1, 10) : 0,
            'customer_discount_amount' => $this->random->int(1, 15),
            'customer_discount_amount_type' => 'percentage',
            'customer_discount_validity' => 30,
            'customer_discount_validity_type' => 'day',
            'registered_notify' => 1,
            'ordered_notify' => $hasOrdered ? 1 : 0,
            'delivered_notify' => $hasOrdered && $this->random->chance(0.8) ? 1 : 0,
            'is_used' => $hasOrdered ? 1 : 0,
            'is_used_by_refer' => $hasOrdered ? 1 : 0,
            'is_checked' => 1,
            ...$this->timestamps($createdAt),
        ]);
    }

    private function buildAddresses(int $customerId, bool $isGuest, int $createdAt, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $city = $this->city();

            $this->writer->add('shipping_addresses', [
                'customer_id' => $customerId,
                'is_guest' => $isGuest ? 1 : 0,
                'contact_person_name' => $this->firstName().' '.$this->lastName(),
                'email' => 'contact'.$customerId.'@loadtest.test',
                'address_type' => self::ADDRESS_TYPES[$index % count(self::ADDRESS_TYPES)],
                'address' => $this->streetAddress(),
                'city' => $city['city'],
                'zip' => $city['zip'],
                'phone' => $this->phoneNumber($customerId, '+8801'),
                'state' => $city['city'],
                'country' => $city['country'],
                'latitude' => (string) ($city['latitude'] + $this->random->float(-0.05, 0.05, 5)),
                'longitude' => (string) ($city['longitude'] + $this->random->float(-0.05, 0.05, 5)),
                'is_billing' => $index === 0 ? 1 : 0,
                'is_saved' => 1,
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function buildGuests(): void
    {
        for ($index = 0; $index < $this->volume->count('guests'); $index++) {
            $id = $this->writer->nextId('guest_users');
            $createdAt = $this->timeline->moment();

            $this->writer->add('guest_users', [
                'id' => $id,
                'ip_address' => '10.'.$this->random->int(0, 255).'.'.$this->random->int(0, 255).'.'.$this->random->int(1, 254),
                'fcm_token' => null,
                'token_hash' => hash('sha256', 'loadtest-guest-'.$id),
                ...$this->timestamps($createdAt),
            ]);

            if ($this->random->chance(0.5)) {
                $this->buildAddresses(customerId: $id, isGuest: true, createdAt: $createdAt, count: 1);
            }
        }
    }

    private function buildSellers(): void
    {
        $withdrawalMethodId = $this->registry->withdrawalMethodId();

        for ($index = 0; $index < $this->volume->count('sellers'); $index++) {
            $isMegaSeller = $index < $this->volume->count('mega_sellers');
            $status = $isMegaSeller ? VendorStatus::APPROVED : (string) $this->random->weighted(self::SELLER_STATUS_WEIGHTS);
            $joinedAt = $this->timeline->between($this->timeline->startOfHistory(), $this->timeline->daysAgo(730 - self::SELLER_ONBOARDING_DAYS));
            $sellerId = $this->writer->add('sellers', $this->sellerRow(status: $status, joinedAt: $joinedAt));
            $shopId = $this->writer->add('shops', $this->shopRow(sellerId: $sellerId, joinedAt: $joinedAt));

            $this->writer->add('seller_wallets', [
                'seller_id' => $sellerId,
                'total_earning' => 0,
                'withdrawn' => 0,
                ...$this->timestamps($joinedAt),
                'commission_given' => 0,
                'pending_withdraw' => 0,
                'delivery_charge_earned' => 0,
                'collected_cash' => 0,
                'total_tax_collected' => 0,
            ]);

            if ($status === VendorStatus::APPROVED && $this->random->chance(0.55)) {
                $this->buildTinDocument(shopId: $shopId, createdAt: $joinedAt);
            }

            if ($status === VendorStatus::APPROVED && $withdrawalMethodId !== null) {
                $this->buildWithdrawMethodInfo(sellerId: $sellerId, methodId: $withdrawalMethodId, createdAt: $joinedAt);
            }
        }
    }

    private function sellerRow(string $status, int $joinedAt): array
    {
        $id = $this->writer->nextId('sellers');
        $isVerified = $status === VendorStatus::APPROVED && $this->random->chance(0.7);
        $hasCustomCommission = $this->random->chance(0.6);

        return [
            'id' => $id,
            'f_name' => $this->firstName(),
            'l_name' => $this->lastName(),
            'phone' => $this->phoneNumber($id, '+8801700'),
            'image' => $this->images->pick(ImagePool::SELLER),
            'email' => 'vendor'.$id.'@loadtest.test',
            'password' => $this->context->passwordHash,
            'status' => $status,
            'is_verified' => $isVerified ? 1 : 0,
            'verified_at' => $isVerified ? $this->stamp($joinedAt + 86400) : null,
            ...$this->timestamps($joinedAt),
            'bank_name' => $this->random->pick(['City Bank', 'BRAC Bank', 'HSBC', 'Standard Chartered', 'Dutch-Bangla Bank']),
            'branch' => $this->random->pick(Vocabulary::CITIES)['city'],
            'account_no' => (string) (1000000000 + $id),
            'holder_name' => $this->firstName().' '.$this->lastName(),
            'sales_commission_percentage' => $hasCustomCommission ? $this->random->int(5, 15) : null,
            'pos_status' => $this->random->chance(0.3) ? 1 : 0,
            'minimum_order_amount' => $this->random->chance(0.2) ? $this->random->int(5, 50) : 0,
            'free_delivery_status' => $this->random->chance(0.25) ? 1 : 0,
            'free_delivery_over_amount' => $this->random->int(50, 200),
            'wholesale_free_delivery_status' => $this->random->chance(0.15) ? 1 : 0,
            'wholesale_free_delivery_over_amount' => $this->random->int(500, 3000),
            'wholesale_minimum_order_amount' => $this->random->chance(0.4) ? $this->random->int(100, 1000) : 0,
            'wholesale_commission_percentage' => $hasCustomCommission ? $this->random->int(3, 10) : null,
            'auction_commission_percentage' => $hasCustomCommission ? $this->random->int(5, 12) : null,
            'stock_limit' => 0,
            'app_language' => $this->random->weighted(self::APP_LANGUAGE_WEIGHTS),
        ];
    }

    private function shopRow(int $sellerId, int $joinedAt): array
    {
        $shopName = $this->random->pick(Vocabulary::BRAND_PREFIXES).$this->random->pick(Vocabulary::BRAND_SUFFIXES).' '.$this->random->pick(['Store', 'Mart', 'Bazaar', 'Outlet', 'Traders', 'Hub', 'Shop', 'Wholesale']);
        $id = $this->writer->nextId('shops');
        $isOnVacation = $this->random->chance(0.02);

        return [
            'id' => $id,
            'seller_id' => $sellerId,
            'author_type' => 'vendor',
            'name' => $shopName,
            'slug' => $this->slugify($shopName, $id),
            'address' => $this->streetAddress().', '.$this->city()['city'],
            'contact' => $this->phoneNumber($sellerId, '+8801700'),
            'image' => $this->images->pick(ImagePool::SHOP),
            'image_storage_type' => self::STORAGE_PUBLIC,
            'bottom_banner' => $this->images->pick(ImagePool::SHOP_BANNER),
            'bottom_banner_storage_type' => self::STORAGE_PUBLIC,
            'offer_banner' => $this->images->pick(ImagePool::SHOP_BANNER),
            'offer_banner_storage_type' => self::STORAGE_PUBLIC,
            'vacation_start_date' => $isOnVacation ? $this->stamp($this->timeline->daysAgo(3)) : null,
            'vacation_end_date' => $isOnVacation ? $this->stamp($this->timeline->now() + 7 * 86400) : null,
            'vacation_duration_type' => $isOnVacation ? 'custom' : null,
            'vacation_note' => $isOnVacation ? 'Back after the holidays.' : null,
            'vacation_status' => $isOnVacation ? 1 : 0,
            'temporary_close' => $this->random->chance(0.01) ? 1 : 0,
            'wholesale_temporary_close' => 0,
            'auction_temporary_close' => 0,
            ...$this->timestamps($joinedAt),
            'banner' => $this->images->pick(ImagePool::SHOP_BANNER),
            'banner_storage_type' => self::STORAGE_PUBLIC,
        ];
    }

    private function buildTinDocument(int $shopId, int $createdAt): void
    {
        foreach ($this->random->pickMany([BusinessModule::RETAIL, BusinessModule::WHOLESALE], $this->random->int(1, 2)) as $businessModule) {
            $this->writer->add('shop_tin_documents', [
                'shop_id' => $shopId,
                'business_module' => $businessModule,
                'tax_identification_number' => 'TIN'.str_pad((string) $shopId, 9, '0', STR_PAD_LEFT),
                'tin_expire_date' => $this->timeline->formatDate($this->timeline->now() + $this->random->int(30, 900) * 86400),
                'tin_certificate' => null,
                'tin_certificate_storage_type' => self::STORAGE_PUBLIC,
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function buildWithdrawMethodInfo(int $sellerId, int $methodId, int $createdAt): void
    {
        $this->writer->add('vendor_withdraw_method_infos', [
            'user_id' => $sellerId,
            'withdraw_method_id' => $methodId,
            'method_name' => 'Bank',
            'method_info' => $this->json(['account_name' => $this->firstName(), 'account_number' => (string) (2000000000 + $sellerId)]),
            'is_active' => 1,
            'is_default' => 1,
            'deleted_at' => null,
            ...$this->timestamps($createdAt),
        ]);
    }

    private function buildEmergencyContacts(array $vendorIds): void
    {
        $ownerIds = [Registry::ADMIN_DELIVERY_OWNER_ID => $this->volume->count('emergency_contacts')];

        foreach ($vendorIds as $vendorId) {
            $ownerIds[$vendorId] = $this->random->int(1, 3);
        }

        foreach ($ownerIds as $ownerId => $contactCount) {
            for ($index = 0; $index < $contactCount; $index++) {
                $id = $this->writer->nextId('emergency_contacts');
                $this->writer->add('emergency_contacts', [
                    'id' => $id,
                    'user_id' => $ownerId,
                    'name' => $this->firstName().' '.$this->lastName(),
                    'country_code' => '+880',
                    'phone' => (string) (1600000000 + $id),
                    'status' => $this->random->chance(0.85) ? 1 : 0,
                    ...$this->timestamps($this->timeline->moment()),
                ]);
            }
        }
    }

    private function buildNewsletterSubscriptions(): void
    {
        for ($index = 0; $index < $this->volume->count('newsletter_subscriptions'); $index++) {
            $id = $this->writer->nextId('subscriptions');
            $this->writer->add('subscriptions', ['id' => $id, 'email' => 'subscriber'.$id.'@loadtest.test', ...$this->timestamps($this->timeline->moment())]);
        }
    }

    private function buildDeliveryMen(): void
    {
        $vendorPool = array_slice(array_column($this->registry->approvedSellers(), 'id'), 0, self::VENDOR_DELIVERY_SELLER_POOL);

        for ($index = 0; $index < $this->volume->count('admin_delivery_men'); $index++) {
            $this->buildDeliveryMan(ownerId: Registry::ADMIN_DELIVERY_OWNER_ID);
        }

        for ($index = 0; $index < $this->volume->count('vendor_delivery_men') && $vendorPool !== []; $index++) {
            $this->buildDeliveryMan(ownerId: $this->random->pick($vendorPool));
        }
    }

    private function buildDeliveryMan(int $ownerId): void
    {
        $id = $this->writer->nextId('delivery_men');
        $joinedAt = $this->timeline->between($this->timeline->startOfHistory(), $this->timeline->daysAgo(60));
        $phone = str_pad((string) (1500000000 + $id), 10, '0', STR_PAD_LEFT);

        $this->writer->add('delivery_men', [
            'id' => $id,
            'seller_id' => $ownerId,
            'f_name' => $this->firstName(),
            'l_name' => $this->lastName(),
            'address' => $this->streetAddress(),
            'country_code' => '+880',
            'phone' => $phone,
            'full_phone' => '+880'.$phone,
            'email' => 'rider'.$id.'@loadtest.test',
            'identity_number' => (string) (9000000000 + $id),
            'identity_type' => $this->random->pick(['nid', 'passport', 'driving_license']),
            'identity_image' => '[]',
            'image' => $this->images->pick(ImagePool::DELIVERY_MAN),
            'password' => $this->context->passwordHash,
            'is_active' => $this->random->chance(0.92) ? 1 : 0,
            'is_online' => $this->random->chance(0.6) ? 1 : 0,
            ...$this->timestamps($joinedAt),
            'app_language' => 'en',
        ]);

        $this->writer->add('deliveryman_wallets', [
            'delivery_man_id' => $id,
            'current_balance' => 0,
            'cash_in_hand' => 0,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
            ...$this->timestamps($joinedAt),
        ]);
    }
}
