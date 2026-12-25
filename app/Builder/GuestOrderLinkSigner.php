<?php

namespace App\Builder;

class GuestOrderLinkSigner
{
    public const PARAMETER = 'order_token';

    public const LIFETIME_DAYS = 30;

    public function sign(int $orderId, string $phone, ?int $expiresAt = null): string
    {
        $expiresAt ??= now()->addDays(self::LIFETIME_DAYS)->getTimestamp();

        return $expiresAt.'.'.$this->signature(orderId: $orderId, phone: $phone, expiresAt: $expiresAt);
    }

    public function verify(int $orderId, ?string $phone, ?string $token): bool
    {
        if (! is_string($token) || ! is_string($phone) || trim($phone) === '' || substr_count($token, '.') !== 1) {
            return false;
        }

        [$expiresAt, $signature] = explode('.', $token);

        if (! ctype_digit($expiresAt) || (int) $expiresAt < now()->getTimestamp()) {
            return false;
        }

        return hash_equals($this->signature(orderId: $orderId, phone: $phone, expiresAt: (int) $expiresAt), $signature);
    }

    private function signature(int $orderId, string $phone, int $expiresAt): string
    {
        return hash_hmac('sha256', 'builder-guest-order|'.$orderId.'|'.$this->normalize($phone).'|'.$expiresAt, (string) config('app.key'));
    }

    private function normalize(string $phone): string
    {
        return preg_replace('/\s+/', '', trim($phone));
    }
}
