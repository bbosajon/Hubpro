<?php

namespace App\Console\Commands;

use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use App\Services\New\VendorWalletService;
use App\Traits\PlaywrightStorageStateTrait;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class E2eQaAccounts extends Command
{
    use PlaywrightStorageStateTrait;

    public const CUSTOMER_EMAIL = 'qa.customer@example.test';

    public const CUSTOMER_PHONE = '+8801700000097';

    public const VENDOR_EMAIL = 'qa.vendor@example.test';

    public const VENDOR_PHONE = '+8801700000098';

    public const DELIVERY_MAN_EMAIL = 'qa.deliveryman@example.test';

    public const DELIVERY_MAN_COUNTRY_CODE = '+880';

    public const DELIVERY_MAN_PHONE = '1700000099';

    private const PASSWORD_LENGTH = 16;

    private const SHOP_NAME = 'QA Vendor Shop';

    private const SHOP_ADDRESS = 'QA Street 1, Dhaka';

    private const CLEARED_LOGIN_FAILURES = ['login_hit_count' => 0, 'is_temp_blocked' => 0, 'temp_block_time' => null];

    protected $signature = 'e2e:qa-accounts
        {--output=playwright/.auth/qa-accounts.json : File the account credentials are written to}';

    protected $description = 'Create or refresh the QA customer, vendor and delivery man with fresh passwords (local and testing only)';

    public function handle(
        CustomerService $customerService,
        VendorService $vendorService,
        ShopService $shopService,
        VendorWalletService $vendorWalletService,
        DeliveryManService $deliveryManService,
    ): int {
        if (! $this->runsInTestEnvironment()) {
            return self::FAILURE;
        }

        $conflict = $this->phoneConflict(customerService: $customerService, vendorService: $vendorService, deliveryManService: $deliveryManService);

        if ($conflict !== null) {
            $this->error($conflict);

            return self::FAILURE;
        }

        $customerPassword = Str::password(self::PASSWORD_LENGTH);
        $vendorPassword = Str::password(self::PASSWORD_LENGTH);
        $deliveryManPassword = Str::password(self::PASSWORD_LENGTH);

        $customer = $this->refreshCustomer(customerService: $customerService, password: $customerPassword);
        $vendor = DB::transaction(fn (): Model => $this->refreshVendor(
            vendorService: $vendorService,
            shopService: $shopService,
            vendorWalletService: $vendorWalletService,
            password: $vendorPassword,
        ));
        $shop = $shopService->findBy(params: ['seller_id' => $vendor->id, 'author_type' => 'vendor']);
        $deliveryMan = $this->refreshDeliveryMan(deliveryManService: $deliveryManService, password: $deliveryManPassword);

        $this->writePrivateJson(data: [
            'customer' => ['email' => self::CUSTOMER_EMAIL, 'phone' => self::CUSTOMER_PHONE, 'password' => $customerPassword, 'id' => (int) $customer->id],
            'vendor' => ['email' => self::VENDOR_EMAIL, 'phone' => self::VENDOR_PHONE, 'password' => $vendorPassword, 'id' => (int) $vendor->id, 'shop_id' => (int) $shop?->id],
            'delivery_man' => ['country_code' => self::DELIVERY_MAN_COUNTRY_CODE, 'phone' => self::DELIVERY_MAN_PHONE, 'password' => $deliveryManPassword, 'id' => (int) $deliveryMan->id],
        ]);

        $this->info("QA accounts written to {$this->option('output')}.");

        return self::SUCCESS;
    }

    private function phoneConflict(CustomerService $customerService, VendorService $vendorService, DeliveryManService $deliveryManService): ?string
    {
        $customer = $customerService->findBy(params: ['phone' => self::CUSTOMER_PHONE]);

        if ($customer !== null && $customer->email !== self::CUSTOMER_EMAIL) {
            return "Customer #{$customer->id} already uses the QA customer phone.";
        }

        $vendor = $vendorService->findBy(params: ['phone' => self::VENDOR_PHONE]);

        if ($vendor !== null && $vendor->email !== self::VENDOR_EMAIL) {
            return "Vendor #{$vendor->id} already uses the QA vendor phone.";
        }

        $deliveryMan = $deliveryManService->findBy(params: ['email' => self::DELIVERY_MAN_EMAIL]);

        if ($deliveryManService->existsWithPhone(phone: self::DELIVERY_MAN_PHONE, countryCode: self::DELIVERY_MAN_COUNTRY_CODE, exceptId: $deliveryMan?->id)) {
            return 'Another delivery man already uses the QA delivery man phone.';
        }

        return null;
    }

    private function refreshCustomer(CustomerService $customerService, string $password): Model
    {
        $columns = ['f_name' => 'QA', 'l_name' => 'Customer', 'email' => self::CUSTOMER_EMAIL, 'phone' => self::CUSTOMER_PHONE, 'password' => $password];
        $customer = $customerService->findBy(params: ['email' => self::CUSTOMER_EMAIL]);

        $customer = $customer === null
            ? $customerService->create(data: $columns)
            : $customerService->update(id: $customer->id, data: $columns);

        $customerService->updateWhere(params: ['id' => $customer->id], data: [
            'is_active' => 1,
            'is_phone_verified' => 1,
            'is_email_verified' => 1,
            'email_verified_at' => now(),
            ...self::CLEARED_LOGIN_FAILURES,
        ]);
        $customerService->ensureReferralCode(id: (int) $customer->id);

        return $customer->refresh();
    }

    private function refreshVendor(
        VendorService $vendorService,
        ShopService $shopService,
        VendorWalletService $vendorWalletService,
        string $password,
    ): Model {
        $vendor = $vendorService->findBy(params: ['email' => self::VENDOR_EMAIL])
            ?? $vendorService->create(data: [
                'f_name' => 'QA',
                'l_name' => 'Vendor',
                'email' => self::VENDOR_EMAIL,
                'phone' => self::VENDOR_PHONE,
                'password' => $password,
                'status' => VendorService::STATUS_APPROVED,
            ]);

        $vendorService->updatePassword(id: $vendor->id, password: $password);
        $vendorService->updateBy(params: ['id' => $vendor->id], data: [
            'f_name' => 'QA',
            'l_name' => 'Vendor',
            'phone' => self::VENDOR_PHONE,
            'status' => VendorService::STATUS_APPROVED,
            ...self::CLEARED_LOGIN_FAILURES,
        ]);

        $shop = $shopService->findBy(params: ['seller_id' => $vendor->id, 'author_type' => 'vendor'])
            ?? $shopService->create(data: [
                'seller_id' => $vendor->id,
                'name' => self::SHOP_NAME,
                'address' => self::SHOP_ADDRESS,
                'contact' => self::VENDOR_PHONE,
            ]);

        $shopService->updateBy(params: ['id' => $shop->id], data: [
            'temporary_close' => 0,
            'wholesale_temporary_close' => 0,
            'auction_temporary_close' => 0,
            'vacation_status' => 0,
        ]);

        $vendorWalletService->createForSeller(sellerId: $vendor->id);

        return $vendor->refresh();
    }

    private function refreshDeliveryMan(DeliveryManService $deliveryManService, string $password): Model
    {
        $columns = [
            'f_name' => 'QA',
            'l_name' => 'Delivery Man',
            'email' => self::DELIVERY_MAN_EMAIL,
            'country_code' => self::DELIVERY_MAN_COUNTRY_CODE,
            'phone' => self::DELIVERY_MAN_PHONE,
            'password' => $password,
            'is_active' => DeliveryManService::STATUS_ACTIVE,
        ];
        $deliveryMan = $deliveryManService->findBy(params: ['email' => self::DELIVERY_MAN_EMAIL]);

        return $deliveryMan === null
            ? $deliveryManService->create(data: [...$columns, 'seller_id' => DeliveryManService::SELLER_ADMIN])
            : $deliveryManService->update(id: $deliveryMan->id, data: $columns);
    }
}
