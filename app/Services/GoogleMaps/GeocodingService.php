<?php

namespace App\Services\GoogleMaps;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

class GeocodingService
{
    private const URL = 'https://maps.googleapis.com/maps/api/geocode/json';

    private const TYPES = [
        'country' => 'country', 'state' => 'administrative_area_level_1',
        'district' => 'administrative_area_level_2', 'subdistrict' => 'administrative_area_level_3',
    ];

    /**
     * @param  array<string, string>  $hierarchy  Region type to English name, starting at the requested region.
     * @return array{status: string, reason: ?string, api_status: ?string, requests: int, stop: bool, coordinates?: array{latitude: string, longitude: string}}
     */
    public function resolve(array $hierarchy, int $delay, int $timeout, int $maxRetries): array
    {
        $key = config('services.google_maps.geocoding_api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('Configure the server-side Google Geocoding API key.');
        }

        $limit = 1 + $maxRetries;
        $result = ['status' => 'failed', 'reason' => 'no_request', 'api_status' => null, 'requests' => 0, 'stop' => false];
        for ($attempt = 1; $attempt <= $limit; $attempt++) {
            $pause = $delay + ($attempt > 1 ? 250 * (2 ** ($attempt - 2)) : 0);
            if ($pause > 0) {
                Sleep::for($pause)->milliseconds();
            }
            try {
                $response = Http::acceptJson()->connectTimeout(min(3, $timeout))->timeout($timeout)
                    ->withoutRedirecting()->get(self::URL, [
                        'address' => implode(', ', $hierarchy), 'language' => 'en', 'region' => 'in',
                        'components' => 'country:IN', 'key' => $key,
                    ]);
            } catch (ConnectionException) {
                $result = ['status' => 'failed', 'reason' => 'connection_or_timeout', 'api_status' => null, 'requests' => $attempt, 'stop' => false];

                continue;
            } catch (Throwable) {
                // HTTP exceptions may carry the credential-bearing request URL.
                return ['status' => 'failed', 'reason' => 'http_client_error', 'api_status' => null, 'requests' => $attempt, 'stop' => true];
            }

            $status = $response->json('status');
            $known = ['OK', 'ZERO_RESULTS', 'OVER_QUERY_LIMIT', 'OVER_DAILY_LIMIT', 'REQUEST_DENIED', 'INVALID_REQUEST', 'UNKNOWN_ERROR'];
            $result = ['status' => 'failed', 'reason' => 'invalid_response', 'api_status' => in_array($status, $known, true) ? $status : null,
                'requests' => $attempt, 'stop' => false];
            if (in_array($status, ['OVER_DAILY_LIMIT', 'REQUEST_DENIED'], true) || in_array($response->status(), [401, 403], true)) {
                return [...$result, 'reason' => 'credentials_billing_or_daily_quota', 'stop' => true];
            }
            if ($response->status() === 429 || $status === 'OVER_QUERY_LIMIT') {
                $result['reason'] = 'quota_limit';
                $result['stop'] = true;

                continue;
            }
            if ($response->serverError() || $status === 'UNKNOWN_ERROR') {
                $result['reason'] = 'temporary_provider_error';

                continue;
            }
            if (! $response->successful() || $status !== 'OK') {
                return [...$result, 'reason' => match ($status) {
                    'ZERO_RESULTS' => 'no_results', 'INVALID_REQUEST' => 'invalid_request', default => 'invalid_response',
                }];
            }

            $results = $response->json('results');
            if (! is_array($results) || ! array_is_list($results) || $results === []) {
                return $result;
            }

            $matches = array_values(array_filter($results, fn (mixed $candidate): bool => $this->matches($candidate, $hierarchy)));
            if (count($matches) !== 1) {
                return [...$result, 'status' => 'manual_review', 'reason' => $matches === [] ? 'no_exact_administrative_match' : 'ambiguous_results'];
            }
            $coordinates = $this->coordinates(data_get($matches[0], 'geometry.location.lat'), data_get($matches[0], 'geometry.location.lng'));
            if ($coordinates === null) {
                return [...$result, 'status' => 'manual_review', 'reason' => 'invalid_coordinates'];
            }

            return [...$result, 'status' => 'resolved', 'reason' => null, 'coordinates' => $coordinates];
        }

        return $result;
    }

    /** @return array{latitude: string, longitude: string}|null */
    public function coordinates(mixed $latitude, mixed $longitude): ?array
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude)
            || ! is_finite((float) $latitude) || ! is_finite((float) $longitude)
            || abs((float) $latitude) > 90 || abs((float) $longitude) > 180
            || ((float) $latitude === 0.0 && (float) $longitude === 0.0)) {
            return null;
        }

        return ['latitude' => number_format((float) $latitude, 7, '.', ''), 'longitude' => number_format((float) $longitude, 7, '.', '')];
    }

    /** @param array<string, string> $hierarchy */
    private function matches(mixed $candidate, array $hierarchy): bool
    {
        if (! is_array($candidate) || ($candidate['partial_match'] ?? false) !== false
            || ! in_array(self::TYPES[array_key_first($hierarchy)], (array) ($candidate['types'] ?? []), true)
            || ! is_array($candidate['address_components'] ?? null)) {
            return false;
        }

        foreach ($hierarchy as $type => $name) {
            $parts = array_values(array_filter($candidate['address_components'], fn (mixed $part): bool => is_array($part)
                && in_array(self::TYPES[$type], (array) ($part['types'] ?? []), true)));
            if (count($parts) !== 1 || ! is_string($parts[0]['long_name'] ?? null)
                || $this->normalized($parts[0]['long_name']) !== $this->normalized($name)
                || ($type === 'country' && ($parts[0]['short_name'] ?? null) !== 'IN')) {
                return false;
            }
        }

        return true;
    }

    private function normalized(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }
}
