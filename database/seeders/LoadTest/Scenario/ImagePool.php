<?php

namespace Database\Seeders\LoadTest\Scenario;

class ImagePool
{
    public const PRODUCT = 'product';

    public const PRODUCT_THUMBNAIL = 'product/thumbnail';

    public const BRAND = 'brand';

    public const CATEGORY = 'category';

    public const SHOP = 'shop';

    public const SHOP_BANNER = 'shop/banner';

    public const AUCTION = 'auction';

    public const ADMIN = 'admin';

    public const CUSTOMER = 'profile';

    public const SELLER = 'seller';

    public const DELIVERY_MAN = 'delivery-man';

    public const NOTIFICATION = 'notification';

    public const CAMPAIGN = 'wholesale/campaign';

    public const REFUND = 'refund';

    public const DELIVERY_PROOF = 'delivery-man/verification-image';

    public const BANNER = 'banner';

    public const MOST_DEMANDED = 'most-demanded';

    private const FALLBACK_IMAGE = 'def.png';

    private const IMAGE_EXTENSIONS = ['webp', 'png', 'jpg', 'jpeg'];

    private const SAVED_VALUE_LIMIT = 5000;

    private const SAVED_SOURCES = [
        self::PRODUCT => [['products', 'images']],
        self::PRODUCT_THUMBNAIL => [['products', 'thumbnail']],
        self::BRAND => [['brands', 'image']],
        self::CATEGORY => [['categories', 'icon']],
        self::SHOP => [['shops', 'image']],
        self::SHOP_BANNER => [['shops', 'banner'], ['shops', 'bottom_banner'], ['shops', 'offer_banner']],
        self::AUCTION => [['auction_products', 'thumbnail'], ['auction_products', 'images']],
        self::ADMIN => [['admins', 'image']],
        self::CUSTOMER => [['users', 'image']],
        self::SELLER => [['sellers', 'image']],
        self::DELIVERY_MAN => [['delivery_men', 'image']],
        self::NOTIFICATION => [['notifications', 'image']],
        self::CAMPAIGN => [['campaigns', 'image']],
        self::REFUND => [['refund_requests', 'images']],
        self::DELIVERY_PROOF => [['order_delivery_verifications', 'image']],
        self::BANNER => [['banners', 'photo']],
        self::MOST_DEMANDED => [['most_demandeds', 'banner']],
    ];

    private array $files = [];

    public function __construct(
        private readonly RandomSource $random,
        private readonly ?Registry $registry = null,
    ) {}

    public function pick(string $folder): string
    {
        $files = $this->filesIn($folder);

        return $files === [] ? self::FALLBACK_IMAGE : $this->random->pick($files);
    }

    public function pickMany(string $folder, int $count): array
    {
        $files = $this->filesIn($folder);

        if ($files === []) {
            return [self::FALLBACK_IMAGE];
        }

        return $this->random->pickMany($files, $count);
    }

    public function hasImages(string $folder): bool
    {
        return $this->filesIn($folder) !== [];
    }

    private function filesIn(string $folder): array
    {
        if (! isset($this->files[$folder])) {
            $filesOnDisk = $this->filesOnDisk($folder);
            $savedFiles = array_values(array_intersect($this->savedFileNames($folder), $filesOnDisk));

            $this->files[$folder] = $savedFiles !== [] ? $savedFiles : $filesOnDisk;
        }

        return $this->files[$folder];
    }

    private function filesOnDisk(string $folder): array
    {
        $directory = base_path('storage/app/public/'.$folder);
        $names = is_dir($directory) ? scandir($directory) : [];

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => $name !== self::FALLBACK_IMAGE && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true),
        ));
    }

    private function savedFileNames(string $folder): array
    {
        if ($this->registry === null) {
            return [];
        }

        $names = [];

        foreach (self::SAVED_SOURCES[$folder] ?? [] as [$table, $column]) {
            foreach ($this->registry->savedValues(table: $table, column: $column, limit: self::SAVED_VALUE_LIMIT) as $value) {
                array_push($names, ...$this->imageNamesIn($value));
            }
        }

        return array_values(array_unique($names));
    }

    private function imageNamesIn(string $value): array
    {
        $decoded = json_decode($value, true);

        if (! is_array($decoded)) {
            return [basename($value)];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $entry): ?string => is_array($entry) ? ($entry['image_name'] ?? null) : (is_string($entry) ? $entry : null),
            $decoded,
        )));
    }
}
