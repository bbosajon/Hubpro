<?php

namespace App\Traits;

use App\Enums\AuthErrorCode;
use App\Services\New\GuestUserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

trait CustomerOwnerTrait
{
    private const GUEST_TOKEN_HEADER = 'X-Guest-Token';

    private const GUEST_FAILURE_ATTRIBUTE = 'guest_identity_failure';

    abstract protected function guestUserService(): GuestUserService;

    /**
     * @return array{id: string, is_guest: bool}|null
     */
    protected function resolveCustomerOwner(Request $request, bool $allowLegacyGuestId = false): ?array
    {
        $customer = auth('api')->user();

        if ($customer !== null) {
            return ['id' => (string) $customer->id, 'is_guest' => false];
        }

        return $this->resolveGuestOwner(request: $request, guestId: $request->input('guest_id'), allowLegacyGuestId: $allowLegacyGuestId);
    }

    /**
     * @return array{id: string, is_guest: bool}|null
     */
    protected function resolveGuestOwner(Request $request, mixed $guestId, bool $allowLegacyGuestId = false): ?array
    {
        $identity = $this->guestUserService()->resolveIdentity(
            guestId: $guestId,
            token: $request->header(self::GUEST_TOKEN_HEADER),
            allowLegacyGuestId: $allowLegacyGuestId,
        );

        if ($identity['guest'] === null) {
            $request->attributes->set(self::GUEST_FAILURE_ATTRIBUTE, $identity['reason']);
            request()->attributes->set(self::GUEST_FAILURE_ATTRIBUTE, $identity['reason']);

            return null;
        }

        $this->guestUserService()->recordActivity(guestUser: $identity['guest']);

        return ['id' => (string) $identity['guest']->id, 'is_guest' => true];
    }

    protected function resolveAssistantGuestId(Request $request): ?string
    {
        $guestId = $request->input('guest_id');

        if ($guestId === null || $guestId === '' || ! is_scalar($guestId)) {
            return null;
        }

        if (is_string($guestId) && Str::isUuid($guestId)) {
            return $guestId;
        }

        $owner = $this->resolveCustomerOwner($request);

        return $owner === null ? null : $owner['id'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function customerOwnerFilters(array $owner): array
    {
        return [
            'customer_id' => $owner['id'],
            'is_guest' => (int) $owner['is_guest'],
        ];
    }

    protected function isGuestCheckoutRefused(array $owner): bool
    {
        return $owner['is_guest'] && ! getWebConfig(name: 'guest_checkout');
    }

    protected function guestCheckoutDisabled(): JsonResponse
    {
        return $this->authError(
            config: config('response.guest_checkout_disabled'),
            errorCode: AuthErrorCode::UNAUTHENTICATED,
        );
    }

    protected function customerOwnerNotResolved(): JsonResponse
    {
        $failure = request()->attributes->get(self::GUEST_FAILURE_ATTRIBUTE);

        $responseKey = match ($failure) {
            GuestUserService::REASON_INVALID => 'response.guest_identity_invalid',
            default => 'response.guest_identity_required',
        };

        return $this->authError(
            config: config($responseKey),
            errorCode: AuthErrorCode::UNAUTHENTICATED,
        );
    }
}
