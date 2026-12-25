<?php

namespace App\Services\New;

use Illuminate\Database\Eloquent\Model;

use function App\Utils\getPaymentGateways;

class DuePaymentOptionsBuilder
{
    private const GATEWAY_IMAGE_DIRECTORY = 'storage/app/public/payment_modules/gateway_image/';

    private const DEFAULT_GATEWAY_IMAGE_DIRECTORY = 'public/assets/back-end/img/modal/payment-methods/';

    public function __construct(private readonly OfflinePaymentMethodService $offlinePaymentMethodService) {}

    public function build(): array
    {
        $gateways = $this->gateways();
        $offlineMethods = $this->offlineMethods();

        return [
            'gateways' => $gateways,
            'offline_methods' => $offlineMethods,
            'has_any' => $gateways !== [] || $offlineMethods !== [],
        ];
    }

    private function gateways(): array
    {
        if ((int) (getWebConfig(name: 'digital_payment')['status'] ?? 0) !== 1) {
            return [];
        }

        return collect(getPaymentGateways())
            ->map(fn (object $gateway): array => [
                'key' => $gateway->key_name,
                'title' => $this->gatewayTitle(gateway: $gateway),
                'image' => $this->gatewayImage(gateway: $gateway),
            ])
            ->values()
            ->all();
    }

    private function gatewayTitle(object $gateway): string
    {
        $title = $this->additionalData(gateway: $gateway)?->gateway_title ?? null;

        return filled($title) ? (string) $title : ucwords(str_replace('_', ' ', (string) $gateway->key_name));
    }

    private function gatewayImage(object $gateway): string
    {
        $image = $this->additionalData(gateway: $gateway)?->gateway_image ?? null;

        if (filled($image) && file_exists(base_path(self::GATEWAY_IMAGE_DIRECTORY.$image))) {
            return dynamicStorage(path: self::GATEWAY_IMAGE_DIRECTORY.$image);
        }

        return dynamicAsset(path: self::DEFAULT_GATEWAY_IMAGE_DIRECTORY.$gateway->key_name.'.png');
    }

    private function additionalData(object $gateway): ?object
    {
        $additionalData = $gateway->additional_data ?? null;

        return is_string($additionalData) ? json_decode($additionalData) : null;
    }

    private function offlineMethods(): array
    {
        if ((int) (getWebConfig(name: 'offline_payment')['status'] ?? 0) !== 1) {
            return [];
        }

        return $this->offlinePaymentMethodService->getList(
            dataLimit: 'all',
            filters: ['status' => OfflinePaymentMethodService::STATUS_ACTIVE],
            sortBy: OfflinePaymentMethodService::SORT_NAME_ASC,
        )->map(fn (Model $method): array => [
            'id' => $method->id,
            'name' => $method->method_name,
            'details' => collect((array) $method->method_fields)->map(fn (array $field): array => [
                'label' => ucfirst(str_replace('_', ' ', (string) ($field['input_name'] ?? ''))),
                'value' => (string) ($field['input_data'] ?? ''),
            ])->values()->all(),
            'inputs' => collect((array) $method->method_informations)->map(fn (array $field): array => [
                'name' => (string) $field['customer_input'],
                'label' => ucfirst(str_replace('_', ' ', (string) $field['customer_input'])),
                'placeholder' => (string) ($field['customer_placeholder'] ?? ''),
                'is_required' => (int) ($field['is_required'] ?? 0) === 1,
            ])->values()->all(),
        ])->values()->all();
    }
}
