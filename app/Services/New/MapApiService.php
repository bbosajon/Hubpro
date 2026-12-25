<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class MapApiService
{
    public const CHECK_GEOCODING = 'geocoding';

    public const CHECK_PLACES = 'places';

    public const CHECK_ROUTES = 'routes';

    private const CONNECTION_TEST_LATITUDE = 40.7128;

    private const CONNECTION_TEST_LONGITUDE = -74.006;

    private const CONNECTION_TEST_SEARCH_TEXT = 'New York';

    private const GEOCODE_URL = 'https://maps.googleapis.com/maps/api/geocode/json';

    private const PLACE_AUTOCOMPLETE_URL = 'https://places.googleapis.com/v1/places:autocomplete';

    private const PLACE_DETAILS_URL = 'https://places.googleapis.com/v1/places/';

    private const DISTANCE_MATRIX_URL = 'https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix';

    private const AUTOCOMPLETE_FIELD_MASK = 'suggestions.placePrediction.placeId,suggestions.placePrediction.text,suggestions.placePrediction.structuredFormat';

    private const PLACE_DETAILS_FIELD_MASK = 'id,displayName,formattedAddress,location,addressComponents';

    private const DISTANCE_FIELD_MASK = 'originIndex,destinationIndex,distanceMeters,duration,status,condition';

    private const GEOCODE_SUCCESS_STATUSES = ['OK', 'ZERO_RESULTS'];

    private const FAILURE = ['status' => 503, 'body' => null];

    private const KEY_LEVEL_FAILURE_REASONS = [
        ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
        ConnectionTestOutcome::REASON_KEY_RESTRICTED,
        ConnectionTestOutcome::REASON_QUOTA_EXCEEDED,
    ];

    private const CACHE_PREFIX = 'maps:';

    private const CACHE_SECONDS = 86400;

    private const CONNECT_TIMEOUT = 3;

    private const REQUEST_TIMEOUT = 8;

    /**
     * @return array{status: int, body: mixed}
     */
    public function geocode(string $apiKey, float $latitude, float $longitude): array
    {
        return $this->cached(key: "geocode:{$latitude},{$longitude}", resolver: fn (): array => $this->send(
            fn () => $this->client()->get(self::GEOCODE_URL, [
                'latlng' => $latitude.','.$longitude,
                'key' => $apiKey,
            ])
        ));
    }

    /**
     * @return array{status: int, body: mixed}
     */
    public function searchPlaces(string $apiKey, string $searchText, ?string $sessionToken = null): array
    {
        return $this->send(fn () => $this->client()
            ->withHeaders($this->placesHeaders(apiKey: $apiKey, fieldMask: self::AUTOCOMPLETE_FIELD_MASK))
            ->post(self::PLACE_AUTOCOMPLETE_URL, array_filter([
                'input' => $searchText,
                'sessionToken' => $sessionToken,
            ], static fn ($value) => $value !== null)));
    }

    /**
     * @return array{status: int, body: mixed}
     */
    public function findPlace(string $apiKey, string $placeId, ?string $sessionToken = null): array
    {
        return $this->cached(key: 'place:'.$placeId, resolver: fn (): array => $this->send(
            fn () => $this->client()
                ->withHeaders($this->placesHeaders(apiKey: $apiKey, fieldMask: self::PLACE_DETAILS_FIELD_MASK))
                ->get(self::PLACE_DETAILS_URL.rawurlencode($placeId), array_filter([
                    'sessionToken' => $sessionToken,
                ], static fn ($value) => $value !== null))
        ));
    }

    /**
     * @return array{status: int, body: mixed}
     */
    public function getDistanceMatrix(
        string $apiKey,
        float $originLatitude,
        float $originLongitude,
        float $destinationLatitude,
        float $destinationLongitude,
    ): array {
        return $this->send(fn () => $this->client()
            ->withHeaders($this->placesHeaders(apiKey: $apiKey, fieldMask: self::DISTANCE_FIELD_MASK))
            ->post(self::DISTANCE_MATRIX_URL, [
                'origins' => [$this->waypoint(latitude: $originLatitude, longitude: $originLongitude)],
                'destinations' => [$this->waypoint(latitude: $destinationLatitude, longitude: $destinationLongitude)],
                'travelMode' => 'DRIVE',
                'routingPreference' => 'TRAFFIC_AWARE',
            ]));
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testServerKey(string $apiKey): array
    {
        $requests = [
            self::CHECK_GEOCODING => fn (): Response => $this->client()->get(self::GEOCODE_URL, [
                'latlng' => self::CONNECTION_TEST_LATITUDE.','.self::CONNECTION_TEST_LONGITUDE,
                'key' => $apiKey,
            ]),
            self::CHECK_PLACES => fn (): Response => $this->client()
                ->withHeaders($this->placesHeaders(apiKey: $apiKey, fieldMask: self::AUTOCOMPLETE_FIELD_MASK))
                ->post(self::PLACE_AUTOCOMPLETE_URL, ['input' => self::CONNECTION_TEST_SEARCH_TEXT]),
            self::CHECK_ROUTES => fn (): Response => $this->client()
                ->withHeaders($this->placesHeaders(apiKey: $apiKey, fieldMask: self::DISTANCE_FIELD_MASK))
                ->post(self::DISTANCE_MATRIX_URL, [
                    'origins' => [$this->waypoint(latitude: self::CONNECTION_TEST_LATITUDE, longitude: self::CONNECTION_TEST_LONGITUDE)],
                    'destinations' => [$this->waypoint(latitude: self::CONNECTION_TEST_LATITUDE, longitude: self::CONNECTION_TEST_LONGITUDE)],
                    'travelMode' => 'DRIVE',
                ]),
        ];

        $checks = array_fill_keys(array_keys($requests), ConnectionTestOutcome::STATE_NOT_CHECKED);
        $firstReason = null;

        foreach ($requests as $check => $request) {
            $reason = $this->serverKeyFailureReason(request: $request);
            $checks[$check] = $reason === null ? ConnectionTestOutcome::STATE_PASSED : ConnectionTestOutcome::STATE_FAILED;
            $firstReason ??= $reason;

            if (in_array($reason, self::KEY_LEVEL_FAILURE_REASONS, true)) {
                break;
            }
        }

        return ['connected' => $firstReason === null, 'reason' => $firstReason, 'checks' => $checks];
    }

    private function serverKeyFailureReason(callable $request): ?string
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            return ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE;
        }

        $body = $response->json();

        if ($response->successful() && ! $this->isProviderError($body)) {
            return null;
        }

        $errorText = strtolower(implode(' ', array_filter([
            is_array($body) ? (string) ($body['error_message'] ?? '') : '',
            is_array($body) ? (string) ($body['error']['message'] ?? '') : '',
            is_array($body) ? implode(' ', array_column((array) ($body['error']['details'] ?? []), 'reason')) : '',
        ])));

        return match (true) {
            str_contains($errorText, 'referer') || str_contains($errorText, 'referrer') => ConnectionTestOutcome::REASON_KEY_RESTRICTED,
            str_contains($errorText, 'api key not valid') || str_contains($errorText, 'api_key_invalid') || str_contains($errorText, 'provided api key is invalid') => ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
            str_contains($errorText, 'billing') || ($body['status'] ?? null) === 'OVER_QUERY_LIMIT' || $response->status() === 429 => ConnectionTestOutcome::REASON_QUOTA_EXCEEDED,
            str_contains($errorText, 'not authorized') || str_contains($errorText, 'not been used') || str_contains($errorText, 'service_disabled') || str_contains($errorText, 'disabled') => ConnectionTestOutcome::REASON_API_DISABLED,
            str_contains($errorText, 'ip address') || str_contains($errorText, 'api_key_ip_address_blocked') => ConnectionTestOutcome::REASON_PERMISSION_DENIED,
            $response->serverError() => ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE,
            default => ConnectionTestOutcome::REASON_UNKNOWN,
        };
    }

    /**
     * @return array{status: int, body: mixed}
     */
    private function send(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            return self::FAILURE;
        }

        $body = $response->json();

        if (! $response->successful() || $this->isProviderError($body)) {
            return self::FAILURE;
        }

        return ['status' => 200, 'body' => $body];
    }

    private function isProviderError(mixed $body): bool
    {
        if (! is_array($body)) {
            return true;
        }

        if (isset($body['error'])) {
            return true;
        }

        return isset($body['status'])
            && ! in_array($body['status'], self::GEOCODE_SUCCESS_STATUSES, true);
    }

    /**
     * @return array{status: int, body: mixed}
     */
    private function cached(string $key, callable $resolver): array
    {
        $cacheKey = self::CACHE_PREFIX.md5($key);
        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        $result = $resolver();

        if ($result['status'] === 200) {
            Cache::put($cacheKey, $result, self::CACHE_SECONDS);
        }

        return $result;
    }

    private function client(): PendingRequest
    {
        return Http::connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::REQUEST_TIMEOUT);
    }

    /**
     * @return array<string, string>
     */
    private function placesHeaders(string $apiKey, string $fieldMask): array
    {
        return [
            'Content-Type' => 'application/json',
            'X-Goog-Api-Key' => $apiKey,
            'X-Goog-FieldMask' => $fieldMask,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function waypoint(float $latitude, float $longitude): array
    {
        return ['waypoint' => ['location' => ['latLng' => [
            'latitude' => $latitude,
            'longitude' => $longitude,
        ]]]];
    }
}
