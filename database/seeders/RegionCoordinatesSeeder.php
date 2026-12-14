<?php

namespace Database\Seeders;

use App\Models\Region;
use App\Services\GoogleMaps\GeocodingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use RuntimeException;

class RegionCoordinatesSeeder extends Seeder
{
    private const CHUNK_SIZE = 100;

    private const DELAY_MS = 200;

    private const TIMEOUT_SECONDS = 15;

    private const MAX_RETRIES = 3;

    private const TYPES = ['country', 'state', 'district', 'subdistrict'];

    public function run(GeocodingService $geocoder): void
    {
        $regions = Region::query()->whereIn('region_type', self::TYPES);
        $total = (clone $regions)->count();
        $eligible = $regions->where(fn (Builder $query): Builder => $query->whereNull('latitude')->orWhereNull('longitude')
            ->orWhere(fn (Builder $zero): Builder => $zero->where('latitude', 0)->where('longitude', 0)));
        $remaining = (clone $eligible)->count();
        $counts = ['Total regions' => $total, 'Processed regions' => 0, 'Updated regions' => 0,
            'Skipped regions' => $total - $remaining, 'Failed regions' => 0, 'API requests' => 0];
        if ($remaining === 0) {
            $this->summary($counts);

            return;
        }

        if (blank(config('services.google_maps.geocoding_api_key'))) {
            throw new RuntimeException('Configure GOOGLE_MAPS_GEOCODING_API_KEY before running this seeder.');
        }
        if ($this->command === null || $this->command->option('no-interaction')
            || ! $this->command->confirm('Does your Google Maps agreement explicitly permit bulk geocoding and permanent storage in this shared region catalogue?')) {
            throw new RuntimeException('Agreement coverage was not confirmed. Run interactively only with the required rights, or use licensed offline data.');
        }

        $names = Region::query()->leftJoin('region_translations as english', fn ($join) => $join
            ->on('english.region_id', '=', 'regions.id')->where('english.locale', 'en'))
            ->toBase()->get(['regions.id', 'regions.parent_id', 'regions.region_type', 'english.name'])->keyBy('id');
        $stopReason = null;
        $eligible->chunkById(self::CHUNK_SIZE, function (Collection $chunk) use ($geocoder, $names, &$counts, &$stopReason): bool {
            foreach ($chunk as $region) {
                $counts['Processed regions']++;
                [$hierarchy, $reason] = $this->hierarchy($region->id, $names);
                if ($reason !== null) {
                    $counts['Failed regions']++;
                    $this->command?->warn("Region {$region->id}: {$reason}.");

                    continue;
                }

                $this->command?->info('Processing: '.implode(', ', $hierarchy));
                $result = $geocoder->resolve($hierarchy, self::DELAY_MS, self::TIMEOUT_SECONDS, self::MAX_RETRIES);
                $counts['API requests'] += $result['requests'];
                if ($result['status'] !== 'resolved') {
                    $counts['Failed regions']++;
                    $this->command?->warn('Coordinates unavailable: '.($result['api_status'] === null ? '' : $result['api_status'].' / ').$result['reason'].'.');
                    if ($result['stop']) {
                        $stopReason = $result['reason'];

                        return false;
                    }

                    continue;
                }

                $updated = Region::query()->whereKey($region->id)
                    ->where('updated_at', $region->getRawOriginal('updated_at'))
                    ->where('latitude', $region->getRawOriginal('latitude'))
                    ->where('longitude', $region->getRawOriginal('longitude'))
                    ->toBase()->update([...$result['coordinates'], 'updated_at' => now()]);
                if ($updated > 0) {
                    $counts['Updated regions']++;
                    $this->command?->info('Success: Coordinates saved.');
                } else {
                    $counts['Skipped regions']++;
                    $this->command?->warn('Skipped: Region changed during lookup.');
                }
            }

            return true;
        });

        $this->summary($counts);
        if ($stopReason !== null) {
            throw new RuntimeException('Region geocoding stopped: '.$stopReason.'.');
        }
    }

    /**
     * @param  Collection<int, object>  $nodes
     * @return array{array<string, string>, ?string}
     */
    private function hierarchy(int $id, Collection $nodes): array
    {
        $seen = [];
        $hierarchy = [];
        $expected = $nodes->get($id)?->region_type;
        while (true) {
            if (isset($seen[$id])) {
                return [[], 'circular hierarchy'];
            }
            $seen[$id] = true;
            $node = $nodes->get($id);
            if ($node === null) {
                return [[], 'missing parent'];
            }
            if ($node->region_type !== $expected || ! in_array($node->region_type, self::TYPES, true)) {
                return [[], 'invalid parent type'];
            }
            if (! is_string($node->name) || trim($node->name) === '') {
                return [[], 'missing English translation'];
            }
            $hierarchy[$node->region_type] = trim($node->name);
            $expected = Region::PARENT_TYPES[$node->region_type];
            if ($node->parent_id === null) {
                return $expected === null ? [$hierarchy, null] : [[], 'missing parent'];
            }
            $id = (int) $node->parent_id;
        }
    }

    /** @param array<string, int> $counts */
    private function summary(array $counts): void
    {
        foreach ($counts as $label => $count) {
            $this->command?->info($label.': '.$count);
        }
    }
}
