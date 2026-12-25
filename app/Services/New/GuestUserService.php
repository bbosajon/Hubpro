<?php

namespace App\Services\New;

use App\Models\GuestUser;
use App\Services\BaseService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class GuestUserService extends BaseService
{
    public const ACTIVITY_REFRESH_HOURS = 24;

    public const TOKEN_BYTES = 32;

    public const REASON_INVALID = 'invalid';

    public function __construct(GuestUser $guestUser)
    {
        parent::__construct($guestUser);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create(['ip_address' => $data['ip_address'] ?? null]);
    }

    /**
     * @return array{guest: Model|null, token: string}
     */
    public function issue(?string $ipAddress = null): array
    {
        $token = $this->generateToken();

        $guest = $this->query()->create([
            'ip_address' => $ipAddress,
            'token_hash' => $this->hashToken(token: $token),
        ]);

        return ['guest' => $guest, 'token' => $token];
    }

    public function findByToken(string $token): ?Model
    {
        $tokenHash = $this->hashToken(token: $token);

        $guest = $this->query()->where('token_hash', $tokenHash)->first();

        return $guest;
    }

    public function isLegacyWindowOpen(): bool
    {
        $legacyUntil = config('app.guest_id_legacy_until');

        if (empty($legacyUntil)) {
            return false;
        }

        return now()->startOfDay()->lte(Carbon::parse($legacyUntil)->startOfDay());
    }

    /**
     * @return array{guest: Model|null, reason: string|null}
     */
    public function resolveIdentity(mixed $guestId, ?string $token, bool $allowLegacyGuestId = false): array
    {
        $hasToken = is_string($token) && $token !== '';
        $hasGuestId = $guestId !== null && $guestId !== '';

        if ($hasGuestId && ! is_scalar($guestId)) {
            return ['guest' => null, 'reason' => self::REASON_INVALID];
        }

        if (! $hasToken && ! $hasGuestId) {
            return ['guest' => null, 'reason' => null];
        }

        if ($hasToken) {
            return $this->resolveByToken(token: $token, guestId: $hasGuestId ? $guestId : null);
        }

        return $allowLegacyGuestId
            ? $this->resolveByLegacyId(guestId: $guestId)
            : ['guest' => null, 'reason' => self::REASON_INVALID];
    }

    public function update(mixed $id, array $data): ?Model
    {
        $record = $this->query()->find($id);

        if ($record === null) {
            return null;
        }

        $record->update(array_filter([
            'ip_address' => $data['ip_address'] ?? null,
            'fcm_token' => $data['fcm_token'] ?? null,
        ], static fn ($value) => $value !== null));

        return $record->refresh();
    }

    public function recordActivity(Model $guestUser): void
    {
        $lastActiveAt = $guestUser->updated_at ?? $guestUser->created_at;

        if ($lastActiveAt !== null && $lastActiveAt->gt(now()->subHours(self::ACTIVITY_REFRESH_HOURS))) {
            return;
        }

        $guestUser->touch();
    }

    private function resolveByToken(string $token, mixed $guestId): array
    {
        $guest = $this->findByToken(token: $token);

        if ($guest === null || ($guestId !== null && (string) $guest->id !== (string) $guestId)) {
            return ['guest' => null, 'reason' => self::REASON_INVALID];
        }

        return ['guest' => $guest, 'reason' => null];
    }

    private function resolveByLegacyId(mixed $guestId): array
    {
        if (! $this->isLegacyWindowOpen()) {
            return ['guest' => null, 'reason' => self::REASON_INVALID];
        }

        $guest = $this->find(id: $guestId);

        if ($guest === null || $guest->token_hash !== null) {
            return ['guest' => null, 'reason' => self::REASON_INVALID];
        }

        Log::info('Legacy guest_id used without a guest token', ['guest_id' => $guest->id]);

        return ['guest' => $guest, 'reason' => null];
    }

    private function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
