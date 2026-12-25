<?php

namespace App\Traits;

use App\Enums\ConnectionTestOutcome;
use Illuminate\Http\JsonResponse;

trait ConnectionTestResponseTrait
{
    protected function connectionTestDemoResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => translate('This option is disabled for demo'),
            'checks' => [],
        ]);
    }

    /**
     * @param  array{connected: bool, reason: ?string, checks: array<string, string>}  $result
     * @param  array<string, string>  $checkLabels
     */
    protected function connectionTestResponse(array $result, array $checkLabels, string $successMessage): JsonResponse
    {
        $checks = [];

        foreach ($result['checks'] as $key => $state) {
            $checks[] = [
                'label' => $checkLabels[$key] ?? $key,
                'state' => $state,
                'state_label' => $this->connectionTestStateLabel(state: $state),
            ];
        }

        return response()->json([
            'status' => $this->connectionTestStatus(result: $result),
            'message' => $result['connected'] ? $successMessage : $this->connectionTestReasonMessage(reason: $result['reason']),
            'checks' => $checks,
        ]);
    }

    /** @param  array{connected: bool, reason: ?string, checks: array<string, string>}  $result */
    private function connectionTestStatus(array $result): string
    {
        if (! $result['connected']) {
            return 'error';
        }

        return in_array(ConnectionTestOutcome::STATE_WARNING, $result['checks'], true) ? 'warning' : 'success';
    }

    private function connectionTestStateLabel(string $state): string
    {
        return match ($state) {
            ConnectionTestOutcome::STATE_PASSED => translate('Passed'),
            ConnectionTestOutcome::STATE_FAILED => translate('Failed'),
            ConnectionTestOutcome::STATE_WARNING => translate('Warning'),
            default => translate('Not checked'),
        };
    }

    private function connectionTestReasonMessage(?string $reason): string
    {
        return match ($reason) {
            ConnectionTestOutcome::REASON_INVALID_CREDENTIALS => translate('The credentials were rejected. Check them and try again.'),
            ConnectionTestOutcome::REASON_INVALID_FORMAT => translate('A value is not in the expected format. Check what you entered and try again.'),
            ConnectionTestOutcome::REASON_HOST_NOT_ALLOWED => translate('This address cannot be used. Enter the public host name your provider gave you.'),
            ConnectionTestOutcome::REASON_PORT_NOT_ALLOWED => translate('This port cannot be used. Use the port your provider gave you.'),
            ConnectionTestOutcome::REASON_HOST_UNREACHABLE => translate('The server could not be reached. Check the host and port, or ask your hosting provider whether outgoing connections are allowed.'),
            ConnectionTestOutcome::REASON_TIMEOUT => translate('The connection timed out. Check the host and port, then try again.'),
            ConnectionTestOutcome::REASON_ENCRYPTION_FAILED => translate('A secure connection could not be made. Check that the encryption matches the port.'),
            ConnectionTestOutcome::REASON_PERMISSION_DENIED => translate('The credentials work but do not have the permission this feature needs.'),
            ConnectionTestOutcome::REASON_API_DISABLED => translate('The credentials work but a required API is not turned on for this project.'),
            ConnectionTestOutcome::REASON_KEY_RESTRICTED => translate('This key is limited to websites, so the server cannot use it. Use a key without website restrictions.'),
            ConnectionTestOutcome::REASON_NOT_FOUND => translate('The provider could not find what you entered. Check the name or ID and try again.'),
            ConnectionTestOutcome::REASON_REGION_MISMATCH => translate('The bucket is in a different region from the one you entered.'),
            ConnectionTestOutcome::REASON_QUOTA_EXCEEDED => translate('The account has no remaining quota or its billing is not active.'),
            ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE => translate('The provider did not answer. Try again in a moment.'),
            ConnectionTestOutcome::REASON_MODE_MISMATCH => translate('These keys belong to the other mode. Use test keys with Test mode and live keys with Live mode.'),
            ConnectionTestOutcome::REASON_KEY_FILE_MISSING => translate('Upload the key file to test the connection.'),
            ConnectionTestOutcome::REASON_SITE_KEY_REJECTED => translate('Google rejected the site key on this website. Check the key and that this domain is added to it.'),
            ConnectionTestOutcome::REASON_KEY_PAIR_MISMATCH => translate('The site key and secret key do not belong together. Use both keys from the same reCAPTCHA site.'),
            default => translate('The connection test failed. Check the credentials and try again.'),
        };
    }
}
