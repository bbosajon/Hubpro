<?php

namespace App\Builder;

use App\Services\New\SettingService;
use Modules\Builder\app\Contracts\PaymentMethodProvider as PaymentMethodProviderContract;

class PaymentMethodProvider implements PaymentMethodProviderContract
{
    public function __construct(private readonly SettingService $settingService) {}

    public function digitalPaymentMethods(): array
    {
        $rows = $this->settingService->getList(
            dataLimit: 'all',
            filters: ['settings_type' => SettingService::PAYMENT_CONFIG_TYPE, 'is_active' => 1],
            sortBy: SettingService::SORT_KEY_NAME_ASC,
        );

        $methods = [];
        foreach ($rows as $row) {
            $extra = json_decode((string) $row->additional_data, true);
            if (! \is_array($extra)) {
                continue;
            }

            $title = trim((string) ($extra['gateway_title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $image = null;
            $filename = $extra['gateway_image'] ?? null;
            if (\is_string($filename) && $filename !== '') {
                $image = dynamicStorage(path: 'storage/app/public/payment_modules/gateway_image/'.$filename);
            }

            $methods[] = [
                'key' => (string) $row->key_name,
                'label' => $title,
                'image' => $image,
            ];
        }

        usort($methods, fn ($a, $b) => strcasecmp($a['label'], $b['label']));

        return $methods;
    }
}
