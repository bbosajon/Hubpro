<?php

namespace App\Services\New\Auth;

use App\Enums\UserType;
use App\Enums\VendorStatus;
use App\Models\DeliveryMan;
use App\Services\New\DeliveryManService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DeliverymanAuthService extends AuthService
{
    private const TOKEN_LENGTH = 50;

    private const TOKEN_LIFETIME_DAYS = 90;

    private const VENDOR_OWNER_RELATION = 'seller:id,status';

    private const PASSWORD_RESET_KEY_PREFIX = 'delivery_man:';

    public function __construct(DeliveryMan $deliveryMan)
    {
        parent::__construct($deliveryMan);
    }

    protected function identityColumns(): array
    {
        return ['phone', 'email'];
    }

    public function userType(): string
    {
        return UserType::DELIVERY_MAN;
    }

    public function findByPhone(string $phone, ?string $countryCode = null): ?Model
    {
        $storedCodes = DeliveryMan::storedCountryCodes(countryCode: $countryCode);

        return $this->query()
            ->with(self::VENDOR_OWNER_RELATION)
            ->wherePhoneUnderCountryCode(phone: $phone, countryCode: $countryCode)
            ->when($storedCodes !== [], fn (Builder $builder) => $builder->orderByRaw('CASE WHEN country_code IN (?, ?) THEN 0 ELSE 1 END', $storedCodes))
            ->orderBy('id')
            ->first();
    }

    public function findForPasswordReset(string $identity, ?string $countryCode = null): ?Model
    {
        return $this->isEmailIdentity(identity: $identity)
            ? $this->findByIdentity(identity: $identity)
            : $this->findByPhone(phone: $identity, countryCode: $countryCode);
    }

    public function requiresCountryCode(string $identity, ?string $countryCode = null): bool
    {
        return DeliveryMan::storedCountryCodes(countryCode: $countryCode) === []
            && ! $this->isEmailIdentity(identity: $identity)
            && $this->query()->where('phone', $identity)->count() > 1;
    }

    public function passwordResetKey(Model $account): string
    {
        return self::PASSWORD_RESET_KEY_PREFIX.$account->id;
    }

    public function smsPhoneNumber(Model $account): string
    {
        return (DeliveryMan::storedCountryCodes(countryCode: $account->country_code)[1] ?? '').$account->phone;
    }

    private function isEmailIdentity(string $identity): bool
    {
        return filter_var($identity, FILTER_VALIDATE_EMAIL) !== false;
    }

    public function findByAccessToken(string $token): ?Model
    {
        return $this->query()
            ->with(self::VENDOR_OWNER_RELATION)
            ->where('auth_token', hash('sha256', $token))
            ->where(fn ($query) => $query->whereNull('auth_token_expires_at')->orWhere('auth_token_expires_at', '>', now()))
            ->first();
    }

    public function issueAccessToken(Model $account): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        $this->query()->where('id', $account->id)->update([
            'auth_token' => hash('sha256', $token),
            'auth_token_expires_at' => now()->addDays(self::TOKEN_LIFETIME_DAYS),
        ]);

        return $token;
    }

    public function revokeAccessToken(Model $account): bool
    {
        return (bool) $this->query()->where('id', $account->id)->update([
            'auth_token' => null,
            'auth_token_expires_at' => null,
        ]);
    }

    public function updatePassword(mixed $id, string $password): bool
    {
        $updated = parent::updatePassword(id: $id, password: $password);

        $this->query()->where('id', $id)->update([
            'auth_token' => null,
            'auth_token_expires_at' => null,
        ]);

        return $updated;
    }

    public function accountStatusReason(Model $account): ?string
    {
        if ((int) $account->is_active !== 1) {
            return self::REASON_INACTIVE;
        }

        if ((int) $account->seller_id === DeliveryManService::SELLER_ADMIN) {
            return null;
        }

        $account->loadMissing(self::VENDOR_OWNER_RELATION);

        return $account->seller?->status === VendorStatus::APPROVED ? null : self::REASON_NOT_APPROVED;
    }
}
