<?php

namespace Modules\Courier\app\Traits;

use Illuminate\Http\JsonResponse;
use Modules\Courier\CourierProviders\CourierProvider;

trait ConnectionTestResponseTrait
{
    /** @param  array{connected: bool, reason: ?string, checks: array<string, string>, probe: string}  $result */
    protected function connectionTestResponse(array $result): JsonResponse
    {
        $checks = [];

        foreach ($result['checks'] as $check => $state) {
            $checks[] = [
                'label' => $this->connectionCheckLabel(check: $check, probe: $result['probe']),
                'state' => $state,
                'state_label' => $this->connectionStateLabel(state: $state),
            ];
        }

        return response()->json([
            'status' => match (true) {
                ! $result['connected'] => 'error',
                in_array(CourierProvider::CONNECTION_STATE_WARNING, $result['checks'], true) => 'warning',
                default => 'success',
            },
            'message' => $result['connected'] ? $this->connectionSuccessMessage(probe: $result['probe']) : $this->connectionReasonMessage(reason: $result['reason']),
            'checks' => $checks,
        ]);
    }

    protected function connectionTestDemoResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => translate('This option is disabled for demo'),
            'checks' => [],
        ]);
    }

    private function connectionCheckLabel(string $check, string $probe): string
    {
        return match ($check) {
            CourierProvider::CONNECTION_CHECK_CREDENTIALS => translate('Credentials accepted by the delivery partner'),
            CourierProvider::CONNECTION_CHECK_STORE => translate('Pickup store found on this account'),
            CourierProvider::CONNECTION_CHECK_FIELDS => translate('Every required field is filled in'),
            CourierProvider::CONNECTION_CHECK_LIVE => $probe === CourierProvider::CONNECTION_PROBE_SIMULATED
                ? translate('Sandbox uses test data, so nothing reaches the delivery partner')
                : translate('Live check needs a real booking'),
            default => $check,
        };
    }

    private function connectionStateLabel(string $state): string
    {
        return match ($state) {
            CourierProvider::CONNECTION_STATE_PASSED => translate('Passed'),
            CourierProvider::CONNECTION_STATE_FAILED => translate('Failed'),
            CourierProvider::CONNECTION_STATE_WARNING => translate('Warning'),
            default => translate('Not checked'),
        };
    }

    private function connectionSuccessMessage(string $probe): string
    {
        return match ($probe) {
            CourierProvider::CONNECTION_PROBE_SIMULATED => translate('The fields look complete. Sandbox mode uses test data, so switch to live to check the real account.'),
            CourierProvider::CONNECTION_PROBE_NONE => translate('The fields look complete. This delivery partner can only be checked by booking a parcel.'),
            default => translate('The delivery partner accepted these credentials. No parcel was booked.'),
        };
    }

    private function connectionReasonMessage(?string $reason): string
    {
        return match ($reason) {
            CourierProvider::CONNECTION_REASON_INVALID_CREDENTIALS => translate('The credentials were rejected. Check them and try again.'),
            CourierProvider::CONNECTION_REASON_STORE_NOT_FOUND => translate('The credentials work, but the pickup store ID is not on this account.'),
            CourierProvider::CONNECTION_REASON_PROVIDER_UNAVAILABLE => translate('The provider did not answer. Try again in a moment.'),
            default => translate('The connection test failed. Check the credentials and try again.'),
        };
    }
}
