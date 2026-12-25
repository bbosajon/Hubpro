<?php

namespace App\Traits;

use App\Enums\ConnectionTestOutcome;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

trait ConnectionTestCheckTrait
{
    /**
     * @param  array<int, string>  $checkOrder
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    protected function orderedConnectionTestResult(array $checkOrder, ?string $reason = null, ?string $failedCheck = null): array
    {
        $checks = [];
        $isFailureReached = false;

        foreach ($checkOrder as $check) {
            if ($isFailureReached) {
                $checks[$check] = ConnectionTestOutcome::STATE_NOT_CHECKED;

                continue;
            }

            $isFailureReached = $reason !== null && $check === $failedCheck;
            $checks[$check] = $isFailureReached ? ConnectionTestOutcome::STATE_FAILED : ConnectionTestOutcome::STATE_PASSED;
        }

        return ['connected' => $reason === null, 'reason' => $reason, 'checks' => $checks];
    }

    protected function connectionTestClient(): PendingRequest
    {
        return Http::connectTimeout(ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS)
            ->timeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS);
    }

    protected function httpFailureReason(Response $response): string
    {
        return match (true) {
            in_array($response->status(), [400, 401], true) => ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
            $response->status() === 403 => ConnectionTestOutcome::REASON_PERMISSION_DENIED,
            $response->status() === 404 => ConnectionTestOutcome::REASON_NOT_FOUND,
            $response->status() === 429 => ConnectionTestOutcome::REASON_QUOTA_EXCEEDED,
            $response->serverError() => ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE,
            default => ConnectionTestOutcome::REASON_UNKNOWN,
        };
    }
}
