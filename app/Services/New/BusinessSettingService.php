<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Enums\WebConfigKey;
use App\Models\BusinessSetting;
use App\Services\BaseService;
use App\Services\Cache\AppCache;
use App\Utils\ImageManager;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Exceptions\RuntimeException as InterventionRuntimeException;
use Intervention\Image\ImageManager as InterventionImageManager;
use PDOException;

class BusinessSettingService extends BaseService
{
    public const COMPANY_IMAGE_DIRECTORY = 'company/';

    public const REASON_FAVICON_NOT_SQUARED = 'favicon_not_squared';

    private const FAVICON_SIZE = 192;

    private const FAVICON_FORMAT = 'png';

    private const FAVICON_BACKGROUND = 'rgba(255, 255, 255, 0)';

    public const PRIVATE_FILE_DISK = 'local';

    public const APPLE_LOGIN_KEY_DIRECTORY = 'apple-login/';

    public const OTP_EXPIRY_TIME = 'otp_expiry_time';

    public const DEFAULT_OTP_EXPIRY_SECONDS = 300;

    public const MINIMUM_OTP_EXPIRY_SECONDS = 30;

    public const DEFAULT_OTP_RESEND_SECONDS = 60;

    public const BUSINESS_MODE = 'business_mode';

    public const BUSINESS_MODE_SINGLE = 'single';

    public const SELLER_REGISTRATION = 'seller_registration';

    public const ACTIVE_AUCTION_FOR_CUSTOMER = 'active_auction_for_customer';

    /** @var array<string, string> */
    public const IN_HOUSE_AVAILABILITY_SETTINGS = [
        'retail' => 'temporary_close',
        'wholesale' => 'wholesale_temporary_close',
        'auction' => 'auction_temporary_close',
    ];

    public const IN_HOUSE_VACATION_MODULES = 'vacation_modules';

    public const IN_HOUSE_VACATION = 'vacation_add';

    public const MINIMUM_ORDER_AMOUNT_BY_SELLER = 'minimum_order_amount_by_seller';

    public const VENDOR_LIST_PRIORITY = 'vendor_list_priority';

    public const TOP_VENDOR_LIST_PRIORITY = 'top_vendor_list_priority';

    /**
     * @var array<string, array{status: string, amount: string}>
     */
    public const IN_HOUSE_FREE_DELIVERY_SETTINGS = [
        'retail' => [
            'status' => 'inhouse_free_delivery_status',
            'amount' => 'free_delivery_over_amount',
        ],
        'wholesale' => [
            'status' => 'wholesale_inhouse_free_delivery_status',
            'amount' => 'wholesale_free_delivery_over_amount',
        ],
    ];

    public const MINIMUM_ORDER_AMOUNT = 'minimum_order_amount';

    public const MINIMUM_ORDER_AMOUNT_STATUS = 'minimum_order_amount_status';

    public const WHOLESALE_IN_HOUSE_MINIMUM_ORDER_AMOUNT = 'wholesale_inhouse_minimum_order_amount';

    /**
     * @var array<string, array{status: string, amount: string}>
     */
    public const IN_HOUSE_MINIMUM_ORDER_AMOUNT_SETTINGS = [
        'retail' => [
            'status' => self::MINIMUM_ORDER_AMOUNT_STATUS,
            'amount' => self::MINIMUM_ORDER_AMOUNT,
        ],
        'wholesale' => [
            'status' => 'wholesale_vendor_can_set_minimum_order_amount',
            'amount' => self::WHOLESALE_IN_HOUSE_MINIMUM_ORDER_AMOUNT,
        ],
    ];

    public const ORDER_VERIFICATION = 'order_verification';

    public const BILLING_INPUT_BY_CUSTOMER = 'billing_input_by_customer';

    public const GUEST_CHECKOUT = 'guest_checkout';

    public const FREE_DELIVERY_STATUS = 'free_delivery_status';

    public const FREE_DELIVERY_RESPONSIBILITY = 'free_delivery_responsibility';

    public const FREE_DELIVERY_OVER_AMOUNT_SELLER = 'free_delivery_over_amount_seller';

    public const FREE_DELIVERY_RESPONSIBILITY_ADMIN = 'admin';

    public const FREE_DELIVERY_RESPONSIBILITY_SELLER = 'seller';

    public const BANNER_FAQ_PAGE = 'banner_faq_page';

    public const JSON_STATUS_ACTIVE = '1';

    public const PRODUCT_BRAND = 'product_brand';

    public const COMPANY_NAME = 'company_name';

    public const MAXIMUM_LOGIN_HIT = 'maximum_login_hit';

    public const TEMPORARY_LOGIN_BLOCK_TIME = 'temporary_login_block_time';

    public const MAXIMUM_OTP_HIT = 'maximum_otp_hit';

    public const OTP_RESEND_TIME = 'otp_resend_time';

    public const TEMPORARY_BLOCK_TIME = 'temporary_block_time';

    public const FIREBASE_OTP_VERIFICATION = 'firebase_otp_verification';

    public const FCM_CREDENTIALS = 'fcm_credentials';

    public const CUSTOMER_FORGOT_PASSWORD_METHOD = 'customer_forgot_password_method';

    public const FORGOT_PASSWORD_METHOD_EMAIL = 'email';

    public const FORGOT_PASSWORD_METHOD_PHONE = 'phone';

    public const FORGOT_PASSWORD_METHODS = [self::FORGOT_PASSWORD_METHOD_EMAIL, self::FORGOT_PASSWORD_METHOD_PHONE];

    public const REFERRAL_EARNING_CUSTOMER = 'ref_earning_customer';

    public const REFERRAL_EARNING_EXCHANGE_RATE = 'ref_earning_exchange_rate';

    public const MAIL_CONFIG = 'mail_config';

    public const MAIL_CONFIG_SENDGRID = 'mail_config_sendgrid';

    public const WALLET_STATUS = 'wallet_status';

    public const CASH_ON_DELIVERY = 'cash_on_delivery';

    public const OFFLINE_PAYMENT = 'offline_payment';

    public const DIGITAL_PAYMENT = 'digital_payment';

    public const REFERRAL_EARNING_STATUS = 'ref_earning_status';

    public const ADVANCED_SEARCH_INDEX_VERSION = 'advanced_search_index_version';

    public const PRODUCT_VISIBILITY_SETTINGS = [
        'temporary_close',
        'wholesale_temporary_close',
        'auction_temporary_close',
        'maintenance_mode',
        'wholesale_feature_status',
        'auction_feature_status',
        self::IN_HOUSE_VACATION,
        self::IN_HOUSE_VACATION_MODULES,
        self::PRODUCT_BRAND,
        'wholesale_show_brand',
        'digital_product',
        'business_mode',
    ];

    private const TABLE_CACHE_KEY = 'business-settings.all';

    private const PRIORITY_SETTING_SUFFIX = '_priority';

    private const DEAL_PRIORITY_SETTING_SUFFIX = '_deal_priority';

    private const AUCTION_SETTING_PREFIX = 'auction_';

    private const STORAGE_URL_SETTINGS = [
        'storage_connection_type',
        'storage_connection_s3_credential',
        'company_web_logo',
        'company_web_logo_png',
        'company_mobile_logo',
        'company_footer_logo',
        'company_fav_icon',
        'loader_gif',
    ];

    private const STORAGE_URL_CACHE_GROUPS = [
        ...CacheGroup::CATALOG_GROUPS,
        CacheGroup::PRODUCTS,
        CacheGroup::SHOPS,
        CacheGroup::CONTENT,
        CacheGroup::PROMOTIONS,
        CacheGroup::WHOLESALE,
    ];

    private const SHOP_AVAILABILITY_SETTINGS = [
        ...self::IN_HOUSE_AVAILABILITY_SETTINGS,
        self::IN_HOUSE_VACATION,
        self::IN_HOUSE_VACATION_MODULES,
    ];

    public function __construct(BusinessSetting $businessSetting)
    {
        parent::__construct($businessSetting);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->query()
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where('value', 'like', "%{$searchValue}%"));

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findBy(array $params, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where($params)->first();
    }

    public function findByJsonValue(array $params, array $value): ?Model
    {
        return $this->query()->where($params)->whereJsonContains('value', $value)->first();
    }

    public function updateBy(array $params, array $data): ?Model
    {
        $record = $this->findBy(params: $params, relations: []);

        return $record === null ? null : $this->update(id: $record->id, data: $data);
    }

    public function create(array $data): ?Model
    {
        $record = $this->query()->create($data);

        $this->forgetGroupsCachingSettingTypes(settingTypes: [$data['type'] ?? null]);

        return $record;
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $previousType = $record->type;

        $record->update($data);

        $this->forgetGroupsCachingSettingTypes(settingTypes: [$previousType, $record->type]);

        return $record->refresh();
    }

    public function updateWhere(array $params, array $data): int
    {
        $affected = $this->query()->where($params)->update($data);

        DB::afterCommit(function () use ($params): void {
            AppCache::forgetGroup(CacheGroup::SETTINGS);
            $this->forgetGroupsCachingSettingTypes(settingTypes: (array) ($params['type'] ?? []));
        });

        return $affected;
    }

    public function updateOrInsert(array $params, array $data): bool
    {
        $this->query()->updateOrInsert($params, [...$data, 'updated_at' => now()]);

        AppCache::forgetGroup(CacheGroup::SETTINGS);
        $this->forgetGroupsCachingSettingTypes(settingTypes: (array) ($params['type'] ?? []));

        return true;
    }

    public function delete(mixed $id): bool
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return false;
        }

        $deleted = (bool) $record->delete();

        $this->forgetGroupsCachingSettingTypes(settingTypes: [$record->type]);

        return $deleted;
    }

    private function forgetGroupsCachingSettingTypes(array $settingTypes): void
    {
        DB::afterCommit(fn () => RequestMemo::forgetPrefixed(prefix: 'web-config:'));

        $groups = [];

        foreach (array_filter($settingTypes, is_string(...)) as $settingType) {
            if (str_ends_with($settingType, self::PRIORITY_SETTING_SUFFIX)) {
                $groups = [...$groups, ...CacheGroup::CATALOG_GROUPS, CacheGroup::PRODUCTS, CacheGroup::SHOPS];
            }

            if (str_ends_with($settingType, self::DEAL_PRIORITY_SETTING_SUFFIX)) {
                $groups[] = CacheGroup::PROMOTIONS;
            }

            if (in_array($settingType, self::STORAGE_URL_SETTINGS, true)) {
                $groups = [...$groups, ...self::STORAGE_URL_CACHE_GROUPS];
            }

            if (str_starts_with($settingType, self::AUCTION_SETTING_PREFIX)) {
                $groups[] = CacheGroup::AUCTION;
            }

            if (in_array($settingType, self::PRODUCT_VISIBILITY_SETTINGS, true)) {
                $groups = [...$groups, CacheGroup::PRODUCTS, CacheGroup::AUCTION];
            }

            if (in_array($settingType, self::SHOP_AVAILABILITY_SETTINGS, true)) {
                $groups[] = CacheGroup::SHOPS;
            }
        }

        AppCache::forgetGroup(...array_unique($groups));
    }

    public function exists(array $params): bool
    {
        return $this->query()->where($params)->exists();
    }

    public function count(array $filters = []): int
    {
        $query = $this->query();

        $this->applyFilters($query, $filters);

        return $query->count();
    }

    public function isTableAvailable(): bool
    {
        try {
            return Schema::hasTable($this->model->getTable());
        } catch (PDOException) {
            return false;
        }
    }

    public function getOtpExpirySeconds(): int
    {
        $configured = (int) $this->getValueByType(type: self::OTP_EXPIRY_TIME, default: self::DEFAULT_OTP_EXPIRY_SECONDS);

        return max(self::MINIMUM_OTP_EXPIRY_SECONDS, $configured);
    }

    public function getOtpResendSeconds(): int
    {
        return (int) $this->getValueByType(type: self::OTP_RESEND_TIME, default: self::DEFAULT_OTP_RESEND_SECONDS);
    }

    public function isFirebaseOtpEnabled(): bool
    {
        $firebaseOtp = $this->getValueByType(type: self::FIREBASE_OTP_VERIFICATION, default: []);

        return is_array($firebaseOtp) && ! empty($firebaseOtp['status']);
    }

    public function getCustomerForgotPasswordMethod(): string
    {
        return $this->getValueByType(type: self::CUSTOMER_FORGOT_PASSWORD_METHOD) === self::FORGOT_PASSWORD_METHOD_EMAIL
            ? self::FORGOT_PASSWORD_METHOD_EMAIL
            : self::FORGOT_PASSWORD_METHOD_PHONE;
    }

    public function isSingleVendorMode(): bool
    {
        return getWebConfig(name: self::BUSINESS_MODE) === self::BUSINESS_MODE_SINGLE;
    }

    public function isCustomerAuctionListingOpen(): bool
    {
        return ! $this->isSingleVendorMode()
            && (int) getWebConfig(name: self::ACTIVE_AUCTION_FOR_CUSTOMER) === 1;
    }

    public function isVendorRegistrationOpen(): bool
    {
        return $this->getValueByType(type: self::BUSINESS_MODE) !== self::BUSINESS_MODE_SINGLE
            && (bool) $this->getValueByType(type: self::SELLER_REGISTRATION, default: 0);
    }

    public function getValueByType(string $type, mixed $default = null): mixed
    {
        $value = $this->getCachedList()->firstWhere('type', $type)?->value;

        return $value !== null ? (json_decode($value, true) ?? $value) : $default;
    }

    public function getStockLimit(): int
    {
        return max((int) $this->getValueByType(type: WebConfigKey::STOCK_LIMIT, default: 0), 0);
    }

    /** @return array<string, mixed> */
    public function getValuesByTypes(array $types): array
    {
        return $this->getCachedList()->whereIn('type', $types)->pluck('value', 'type')->toArray();
    }

    public function getCachedList(): Collection
    {
        return AppCache::remember(group: CacheGroup::SETTINGS, key: self::TABLE_CACHE_KEY, build: fn () => $this->query()->get());
    }

    /** @return array{image_name: string, storage: string} */
    public function storeImage(string $type, string $directory, string $format, UploadedFile $image): array
    {
        return $this->replaceStoredImage(
            oldImageName: $this->storedImageName(type: $type),
            directory: $directory,
            format: $format,
            image: $image,
        );
    }

    /** @return array{image: array{image_name: string, storage: string}, reason: ?string} */
    public function storeFavicon(string $type, string $directory, UploadedFile $image): array
    {
        $squareImage = $this->makeSquareFavicon(image: $image);

        if ($squareImage === null) {
            return [
                'image' => $this->storeImageAsUploaded(type: $type, directory: $directory, image: $image),
                'reason' => self::REASON_FAVICON_NOT_SQUARED,
            ];
        }

        try {
            return [
                'image' => $this->storeImageAsUploaded(type: $type, directory: $directory, image: $squareImage),
                'reason' => null,
            ];
        } finally {
            unlink($squareImage->getPathname());
        }
    }

    private function makeSquareFavicon(UploadedFile $image): ?UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'favicon');

        foreach ($this->availableImageManagers() as $imageManager) {
            try {
                $imageManager->read($image)
                    ->contain(width: self::FAVICON_SIZE, height: self::FAVICON_SIZE, background: self::FAVICON_BACKGROUND)
                    ->toPng()
                    ->save($path);

                return new UploadedFile(path: $path, originalName: 'favicon.'.self::FAVICON_FORMAT, mimeType: 'image/png', test: true);
            } catch (InterventionRuntimeException) {
                continue;
            }
        }

        unlink($path);

        return null;
    }

    /** @return list<InterventionImageManager> */
    private function availableImageManagers(): array
    {
        return array_values(array_filter([
            extension_loaded('gd') ? InterventionImageManager::gd() : null,
            extension_loaded('imagick') ? InterventionImageManager::imagick() : null,
        ]));
    }

    /** @return array{image_name: string, storage: string} */
    private function storeImageAsUploaded(string $type, string $directory, UploadedFile $image): array
    {
        $oldImageName = $this->storedImageName(type: $type);

        return [
            'image_name' => empty($oldImageName)
                ? ImageManager::file_upload(dir: $directory, format: self::FAVICON_FORMAT, file: $image)
                : ImageManager::update(dir: $directory, old_image: $oldImageName, format: self::FAVICON_FORMAT, image: $image, file_type: 'file'),
            'storage' => $this->storageDisk(),
        ];
    }

    private function storedImageName(string $type): string
    {
        $storedValue = (string) $this->findBy(params: ['type' => $type])?->value;
        $decodedValue = json_decode($storedValue, true);

        return is_array($decodedValue) ? (string) ($decodedValue['image_name'] ?? '') : $storedValue;
    }

    public function replacePrivateFile(?string $oldFileName, string $directory, string $format, UploadedFile $file): string
    {
        $disk = Storage::disk(self::PRIVATE_FILE_DISK);
        $fileName = now()->toDateString().'-'.uniqid().'.'.$format;

        $disk->putFileAs(path: rtrim($directory, '/'), file: $file, name: $fileName);

        if (! empty($oldFileName) && basename($oldFileName) !== $fileName) {
            $disk->delete($directory.basename($oldFileName));
        }

        return $fileName;
    }

    /** @return array{image_name: string, storage: string} */
    public function replaceStoredImage(?string $oldImageName, string $directory, string $format, UploadedFile $image): array
    {
        return [
            'image_name' => empty($oldImageName)
                ? ImageManager::upload(dir: $directory, format: $format, image: $image)
                : ImageManager::update(dir: $directory, old_image: $oldImageName, format: $format, image: $image),
            'storage' => $this->storageDisk(),
        ];
    }

    public function deleteStoredImage(string $directory, ?string $imageName): void
    {
        if (empty($imageName)) {
            return;
        }

        ImageManager::delete($directory.$imageName);
    }

    public function isPaymentMethodEnabled(string $setting): bool
    {
        return (int) (getWebConfig(name: $setting)['status'] ?? 0) === 1;
    }

    public function isMailActive(): bool
    {
        foreach ([self::MAIL_CONFIG, self::MAIL_CONFIG_SENDGRID] as $setting) {
            if ((int) (getWebConfig(name: $setting)['status'] ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }
}
