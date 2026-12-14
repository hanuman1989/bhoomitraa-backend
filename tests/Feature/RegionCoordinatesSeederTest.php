<?php

use App\Models\Region;
use App\Services\GoogleMaps\GeocodingService;
use Database\Seeders\RegionCoordinatesSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(LazilyRefreshDatabase::class);

const REGION_COORDINATE_APPROVAL = 'Does your Google Maps agreement explicitly permit bulk geocoding and permanent storage in this shared region catalogue?';

beforeEach(function () {
    config(['services.google_maps.geocoding_api_key' => 'test-key']);
    Http::preventStrayRequests();
    Sleep::fake();
});

function coordinateFixture(): array
{
    $country = Region::factory()->withEnglishName('India')->create(['code' => 'IN']);
    $state = Region::factory()->under($country)->withEnglishName('Rajasthan')->create();
    $district = Region::factory()->under($state)->withEnglishName('Jaipur')->create(['is_active' => false]);
    $subdistrict = Region::factory()->under($district)->withEnglishName('Chomu')->create();

    return [$country, $state, $district, $subdistrict];
}

function coordinateGoogleResult(): array
{
    return ['types' => ['administrative_area_level_2'], 'address_components' => [
        ['types' => ['country'], 'short_name' => 'IN', 'long_name' => 'India'],
        ['types' => ['administrative_area_level_1'], 'long_name' => 'Rajasthan'],
        ['types' => ['administrative_area_level_2'], 'long_name' => 'Jaipur'],
    ], 'geometry' => ['location' => ['lat' => 26.91234567, 'lng' => 75.79]]];
}

test('blocks non-interactive execution before any lookup or update', function () {
    [$country] = coordinateFixture();
    Http::fake();

    expect(fn () => $this->artisan('db:seed', ['--class' => RegionCoordinatesSeeder::class, '--no-interaction' => true])->run())
        ->toThrow(RuntimeException::class, 'Agreement coverage was not confirmed');

    expect($country->refresh()->latitude)->toBeNull();
    Http::assertNothingSent();
});

test('reports a missing key without making any network requests', function () {
    coordinateFixture();
    config(['services.google_maps.geocoding_api_key' => null]);
    Http::fake();

    expect(fn () => $this->seed(RegionCoordinatesSeeder::class))->toThrow(RuntimeException::class, 'Configure GOOGLE_MAPS_GEOCODING_API_KEY');
    Http::assertNothingSent();
});

test('updates incomplete and zero coordinate pairs for all hierarchy levels after confirmation', function () {
    [$country, $state, $district, $subdistrict] = coordinateFixture();
    $complete = Region::factory()->under($state)->withEnglishName('Existing district')->create(['latitude' => 27, 'longitude' => 76]);
    $district->update(['latitude' => 0, 'longitude' => 0]);
    $subdistrict->update(['longitude' => 75]);
    $components = coordinateGoogleResult()['address_components'];
    $components[] = ['types' => ['administrative_area_level_3'], 'long_name' => 'Chomu'];
    $expected = [
        'India' => ['country', 1], 'Rajasthan, India' => ['administrative_area_level_1', 2],
        'Jaipur, Rajasthan, India' => ['administrative_area_level_2', 3], 'Chomu, Jaipur, Rajasthan, India' => ['administrative_area_level_3', 4],
    ];
    Http::fake(['https://maps.googleapis.com/*' => function (Request $request) use ($expected, $components) {
        [$type, $length] = $expected[$request['address']];
        expect($request['key'])->toBe('test-key');
        expect($request['components'])->toBe('country:IN');
        expect($request['region'])->toBe('in');
        expect($request['language'])->toBe('en');

        return Http::response(['status' => 'OK', 'results' => [[...coordinateGoogleResult(),
            'types' => [$type], 'address_components' => array_slice($components, 0, $length),
        ]]]);
    }]);

    $this->artisan('db:seed', ['--class' => RegionCoordinatesSeeder::class])
        ->expectsConfirmation(REGION_COORDINATE_APPROVAL, 'yes')
        ->expectsOutputToContain('Updated regions: 4')->expectsOutputToContain('Skipped regions: 1')->assertSuccessful();
    $this->seed(RegionCoordinatesSeeder::class);

    expect($district->refresh()->only(['latitude', 'longitude', 'is_active']))->toBe([
        'latitude' => '26.9123457', 'longitude' => '75.7900000', 'is_active' => false,
    ]);
    expect($complete->refresh()->latitude)->toBe('27.0000000');
    Http::assertSentCount(4);
});

test('skips incomplete hierarchies and leaves an existing coordinate intact on a miss', function () {
    [$country, $state, $district, $subdistrict] = coordinateFixture();
    Region::query()->whereIn('id', [$country->id, $state->id, $subdistrict->id])->update(['latitude' => 27, 'longitude' => 76]);
    $district->update(['longitude' => 77]);
    Region::factory()->withEnglishName('Orphan')->create(['region_type' => 'state']);
    Region::factory()->under($state)->create();
    $cycle = Region::factory()->under($district)->withEnglishName('Circular')->create();
    DB::table('regions')->where('id', $cycle->id)->update(['parent_id' => $cycle->id]);
    Http::fake(['https://maps.googleapis.com/*' => Http::response(['status' => 'ZERO_RESULTS'])]);

    $this->artisan('db:seed', ['--class' => RegionCoordinatesSeeder::class])
        ->expectsConfirmation(REGION_COORDINATE_APPROVAL, 'yes')->expectsOutputToContain('missing parent')
        ->expectsOutputToContain('missing English translation')->expectsOutputToContain('circular hierarchy')
        ->expectsOutputToContain('ZERO_RESULTS')->assertSuccessful();

    expect($district->refresh()->latitude)->toBeNull();
    expect($district->longitude)->toBe('77.0000000');
    Http::assertSentCount(1);
});

test('rejects responses for the wrong administrative region or unreliable coordinates', function (string $case, string $reason) {
    $result = coordinateGoogleResult();
    $results = match ($case) {
        'city' => [[...$result, 'types' => ['locality']]],
        'partial' => [[...$result, 'partial_match' => true]],
        'ambiguous' => [$result, $result],
        'wrong parent' => [[...$result, 'address_components' => array_replace($result['address_components'], [
            1 => ['types' => ['administrative_area_level_1'], 'long_name' => 'Other State'],
        ])]],
        'out of range' => [[...$result, 'geometry' => ['location' => ['lat' => 91, 'lng' => 75.79]]]],
    };
    Http::fake(['https://maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => $results])]);

    expect(app(GeocodingService::class)->resolve(['district' => 'Jaipur', 'state' => 'Rajasthan', 'country' => 'India'], 200, 15, 3))
        ->toMatchArray(['status' => 'manual_review', 'reason' => $reason, 'requests' => 1]);
})->with([
    ['city', 'no_exact_administrative_match'], ['partial', 'no_exact_administrative_match'], ['ambiguous', 'ambiguous_results'],
    ['wrong parent', 'no_exact_administrative_match'], ['out of range', 'invalid_coordinates'],
]);

test('stops on credentials or daily quota and limits retryable failures to three retries', function (string $case, int $requests, bool $stop) {
    Http::fake(['https://maps.googleapis.com/*' => match ($case) {
        'timeout' => Http::failedConnection('Synthetic timeout'),
        '429' => Http::response([], 429),
        default => Http::response(['status' => $case]),
    }]);

    expect(app(GeocodingService::class)->resolve(['country' => 'India'], 200, 15, 3))
        ->toMatchArray(['status' => 'failed', 'requests' => $requests, 'stop' => $stop]);
    Http::assertSentCount($requests);
})->with([
    ['REQUEST_DENIED', 1, true], ['OVER_DAILY_LIMIT', 1, true], ['OVER_QUERY_LIMIT', 4, true],
    ['429', 4, true], ['timeout', 4, false],
]);
