<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Support\PublicUrlGuard;
use App\Traits\ConnectionTestCheckTrait;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Illuminate\Support\Str;
use InvalidArgumentException;

class StorageConnectionService
{
    use ConnectionTestCheckTrait;

    public const CHECK_SERVER = 'server';

    public const CHECK_CREDENTIALS = 'credentials';

    public const CHECK_BUCKET = 'bucket';

    public const CHECK_UPLOAD = 'upload';

    public const CHECK_DELETE = 'delete';

    private const AMAZON_HOST_SUFFIX = 'amazonaws.com';

    private const TEST_OBJECT_PREFIX = '.connection-test-';

    private const TEST_OBJECT_BODY = 'connection test';

    private const CREDENTIAL_ERROR_CODES = ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'ExpiredToken', 'InvalidClientTokenId'];

    private const REGION_ERROR_CODES = ['PermanentRedirect', 'AuthorizationHeaderMalformed', 'IllegalLocationConstraintException'];

    private const PERMISSION_ERROR_CODES = ['AccessDenied', 'AllAccessDisabled'];

    /**
     * @param  array<string, mixed>  $credential
     * @return array<string, mixed>
     */
    public function getS3ClientConfig(array $credential): array
    {
        $config = [
            'version' => 'latest',
            'region' => $credential['region'],
            'credentials' => [
                'key' => $credential['key'],
                'secret' => $credential['secret'],
                'region' => $credential['region'],
            ],
        ];

        if ($this->isCustomEndpoint(endpoint: $credential['endpoint'] ?? null)) {
            $config['endpoint'] = $credential['endpoint'];
        }

        return $config;
    }

    /** @param  array<string, mixed>  $credential */
    public function isS3BucketReachable(array $credential): bool
    {
        try {
            $this->createS3Client(config: $this->getS3ClientConfig(credential: $credential))
                ->headBucket(['Bucket' => (string) $credential['bucket']]);
        } catch (AwsException|InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testS3Connection(string $key, string $secret, string $region, string $bucket, ?string $endpoint): array
    {
        if ($this->isCustomEndpoint(endpoint: $endpoint) && ! PublicUrlGuard::isSafe(url: (string) $endpoint)) {
            return $this->s3TestResult(reason: ConnectionTestOutcome::REASON_HOST_NOT_ALLOWED, failedCheck: self::CHECK_SERVER);
        }

        $config = $this->getS3ClientConfig(credential: ['key' => $key, 'secret' => $secret, 'region' => $region, 'endpoint' => $endpoint]) + [
            'retries' => 0,
            'http' => [
                'connect_timeout' => ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS,
                'timeout' => ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS,
            ],
        ];

        try {
            $client = $this->createS3Client(config: $config);
        } catch (InvalidArgumentException) {
            return $this->s3TestResult(reason: ConnectionTestOutcome::REASON_INVALID_FORMAT, failedCheck: self::CHECK_SERVER);
        }

        $objectKey = self::TEST_OBJECT_PREFIX.Str::uuid()->toString().'.txt';

        try {
            $client->putObject(['Bucket' => $bucket, 'Key' => $objectKey, 'Body' => self::TEST_OBJECT_BODY]);
        } catch (AwsException $exception) {
            return $this->s3FailureResult(exception: $exception, permissionCheck: self::CHECK_UPLOAD);
        } catch (InvalidArgumentException) {
            return $this->s3TestResult(reason: ConnectionTestOutcome::REASON_INVALID_FORMAT, failedCheck: self::CHECK_BUCKET);
        }

        try {
            $client->deleteObject(['Bucket' => $bucket, 'Key' => $objectKey]);
        } catch (AwsException $exception) {
            return $this->s3FailureResult(exception: $exception, permissionCheck: self::CHECK_DELETE);
        }

        return $this->s3TestResult(reason: null, failedCheck: null);
    }

    protected function createS3Client(array $config): S3Client
    {
        return new S3Client($config);
    }

    private function isCustomEndpoint(?string $endpoint): bool
    {
        return ! empty($endpoint) && ! str_contains($endpoint, self::AMAZON_HOST_SUFFIX);
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function s3FailureResult(AwsException $exception, string $permissionCheck): array
    {
        $errorCode = (string) $exception->getAwsErrorCode();
        $statusCode = (int) $exception->getStatusCode();

        return match (true) {
            $exception->getResponse() === null => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_HOST_UNREACHABLE, failedCheck: self::CHECK_SERVER),
            in_array($errorCode, self::CREDENTIAL_ERROR_CODES, true) => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_INVALID_CREDENTIALS, failedCheck: self::CHECK_CREDENTIALS),
            $errorCode === 'NoSuchBucket' || $statusCode === 404 => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_NOT_FOUND, failedCheck: self::CHECK_BUCKET),
            in_array($errorCode, self::REGION_ERROR_CODES, true) || $statusCode === 301 => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_REGION_MISMATCH, failedCheck: self::CHECK_BUCKET),
            in_array($errorCode, self::PERMISSION_ERROR_CODES, true) || $statusCode === 403 => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_PERMISSION_DENIED, failedCheck: $permissionCheck),
            $statusCode >= 500 => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE, failedCheck: self::CHECK_SERVER),
            default => $this->s3TestResult(reason: ConnectionTestOutcome::REASON_UNKNOWN, failedCheck: $permissionCheck),
        };
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function s3TestResult(?string $reason, ?string $failedCheck): array
    {
        return $this->orderedConnectionTestResult(
            checkOrder: [self::CHECK_SERVER, self::CHECK_CREDENTIALS, self::CHECK_BUCKET, self::CHECK_UPLOAD, self::CHECK_DELETE],
            reason: $reason,
            failedCheck: $failedCheck,
        );
    }
}
