<?php

namespace App\Traits;

use Illuminate\Support\Str;

trait ReferralCodeTrait
{
    private const REFERRAL_CODE_LENGTH = 20;

    public function generateReferralCode(): string
    {
        do {
            $code = strtoupper(Str::random(self::REFERRAL_CODE_LENGTH));
        } while ($this->query()->where('referral_code', $code)->exists());

        return $code;
    }
}
