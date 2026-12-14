<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Import the supplied data.gov.in LGD state/district snapshots. Run serially. */
class RegionSeeder extends Seeder
{
    private array $report = [];

    private array $matched = [];

    public function run(): void
    {
        $this->report = [
            'created' => 0, 'reused' => 0, 'missing_hindi' => [],
            'hindi_added' => 0, 'hindi_updated' => 0, 'hindi_differences' => [], 'legacy_codes_preserved' => [],
            'name_differences' => [], 'existing_not_in_snapshot' => [],
        ];
        $this->matched = [];
        // Prefer the renamed file; retain compatibility with the original filename.
        $states = $this->readRecords(file_exists(database_path('data/regions/states.json')) ? 'states.json' : 'stats.json');
        $districts = $this->readRecords('district.json');
        $this->validateData($states, $districts);

        // Deterministic ordering on a fresh database; no hardcoded local IDs.
        usort($states, fn ($a, $b) => strcmp($a['state_name_english'], $b['state_name_english']));
        usort($districts, fn ($a, $b) => [$a['state_code'], $a['district_name_english']] <=> [$b['state_code'], $b['district_name_english']]);

        DB::transaction(function () use ($states, $districts): void {
            $india = $this->saveRegion('country', null, 'IN', 'India', 'भारत', true);
            $stateIds = [];
            foreach ($states as $state) {
                $number = (int) $state['state_code'];
                $code = 'LGD-ST-'.$number;
                $hi = trim($state['state_name_hindi']);
                $stateIds[$number] = $this->saveRegion(
                    'state', $india, $code, trim($state['state_name_english']), $hi
                );
            }
            foreach ($districts as $district) {
                $state = (int) $district['state_code'];
                $number = (int) $district['district_code'];
                $code = 'LGD-DT-'.$number;
                $hi = trim($district['district_name_hindi']);
                $this->saveRegion('district', $stateIds[$state], $code,
                    trim($district['district_name_english']), $hi);
            }

            // Report unmatched existing entries, but never delete or deactivate them.
            $existing = DB::table('regions as r')
                ->leftJoin('region_translations as t', function ($join) {
                    $join->on('t.region_id', '=', 'r.id')->where('t.locale', '=', 'en');
                })
                ->where(function ($query) use ($india, $stateIds) {
                    $query->where(fn ($q) => $q->where('r.region_type', 'state')->where('r.parent_id', $india))
                        ->orWhere(fn ($q) => $q->where('r.region_type', 'district')->whereIn('r.parent_id', array_values($stateIds)));
                })
                ->select('r.id', 'r.code', 'r.parent_id', 'r.region_type', 't.name')
                ->get();
            foreach ($existing as $row) {
                if (! isset($this->matched[(int) $row->id])) {
                    $this->report['existing_not_in_snapshot'][] = (array) $row;
                }
            }
        });

        $path = storage_path('app/region-import-report.json');
        $json = json_encode($this->report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (@file_put_contents($path, $json.PHP_EOL, LOCK_EX) === false) {
            $this->command?->warn('Import committed, but report could not be written: '.$path);
        } else {
            $this->command?->info('Report: '.$path);
        }
        $this->command?->info(sprintf('Regions created: %d; reused: %d; Hindi added: %d; Hindi updated: %d; existing invalid Hindi: %d.',
            $this->report['created'], $this->report['reused'], $this->report['hindi_added'],
            $this->report['hindi_updated'], count($this->report['missing_hindi'])));
    }

    private function readRecords(string $filename): array
    {
        $data = $this->readJson($filename);
        $records = $data['records'] ?? null;
        if (! is_array($records) || ! array_is_list($records) || $records === []) {
            throw new RuntimeException("Invalid or empty records array in {$filename}.");
        }
        if ((string) ($data['status'] ?? '') !== 'ok' || (string) ($data['offset'] ?? '') !== '0'
            || (string) ($data['total'] ?? '') !== (string) count($records)
            || (string) ($data['count'] ?? '') !== (string) count($records)) {
            throw new RuntimeException("Incomplete or unsuccessful LGD export: {$filename}.");
        }

        return $records;
    }

    private function readJson(string $filename): array
    {
        $path = database_path('data/regions/'.$filename);
        if (! is_readable($path) || ($raw = file_get_contents($path)) === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }
        // Accept UTF-8 BOM in manually edited JSON files.
        $raw = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($data)) {
            throw new RuntimeException("Expected a JSON object in {$path}.");
        }

        return $data;
    }

    private function validateData(array $states, array $districts): void
    {
        $stateCodes = $districtCodes = $stateNames = $districtNames = [];
        foreach ($states as $row) {
            $code = $this->positiveCode($row['state_code'] ?? null);
            $name = $this->validatedName($row['state_name_english'] ?? null);
            $this->validatedHindi($row['state_name_hindi'] ?? null, 'LGD-ST-'.$code);
            $key = $this->normalize($name);
            if (isset($stateCodes[$code]) || isset($stateNames[$key])) {
                throw new RuntimeException("Duplicate state code/name: {$code} {$name}.");
            }
            if (! in_array($row['state_or_ut'] ?? null, ['S', 'U'], true)) {
                throw new RuntimeException("Invalid state_or_ut: {$code}.");
            }
            $stateCodes[$code] = $key;
            $stateNames[$key] = true;
        }
        foreach ($districts as $row) {
            $parent = $this->positiveCode($row['state_code'] ?? null);
            $code = $this->positiveCode($row['district_code'] ?? null);
            $name = $this->validatedName($row['district_name_english'] ?? null);
            $this->validatedHindi($row['district_name_hindi'] ?? null, 'LGD-DT-'.$code);
            $key = $parent.':'.$this->normalize($name);
            if (! isset($stateCodes[$parent]) || $stateCodes[$parent] !== $this->normalize($this->validatedName($row['state_name_english'] ?? null))) {
                throw new RuntimeException("Missing or inconsistent state for district {$code}.");
            }
            if (isset($districtCodes[$code]) || isset($districtNames[$key])) {
                throw new RuntimeException("Duplicate district code/name: {$code} {$name}.");
            }
            $districtCodes[$code] = $districtNames[$key] = true;
        }
    }

    private function positiveCode(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)) {
            throw new RuntimeException('Invalid LGD code.');
        }

        return (int) $value;
    }

    private function validatedName(mixed $name): string
    {
        if (! is_string($name) || trim($name) === '' || $this->length(trim($name)) > 150) {
            throw new RuntimeException('Invalid or oversized English region name.');
        }

        return trim($name);
    }

    private function normalize(string $name): string
    {
        // Gangapur City and Gangapurcity match; no fuzzy geographic matching.
        return preg_replace('/[\s\p{P}]+/u', '', (function_exists('mb_strtolower') ? mb_strtolower(trim($name), 'UTF-8') : strtolower(trim($name)))) ?? '';
    }

    private function length(string $name): int
    {
        return preg_match_all('/./us', $name);
    }

    private function isHindiScript(string $name): bool
    {
        return preg_match('/[\x{0904}-\x{0939}]/u', $name) === 1
            && preg_match('/^[\x{0900}-\x{097F}\x{200C}\x{200D}\s().,\-–—0-9]+$/uD', $name) === 1;
    }

    private function validatedHindi(mixed $name, string $code): string
    {
        if (! is_string($name) || ! $this->isHindiScript(trim($name)) || $this->length(trim($name)) > 150) {
            throw new RuntimeException("Missing, invalid or oversized Hindi name for {$code}.");
        }

        return trim($name);
    }

    private function saveRegion(string $type, ?int $parent, string $code, string $en, string $hi,
        bool $country = false): int
    {
        $en = $this->validatedName($en);
        $hi = $this->validatedHindi($hi, $code);
        $now = now('UTC');
        $byCode = DB::table('regions')->where('code', $code)->get();
        if ($byCode->count() > 1) {
            throw new RuntimeException("Multiple database regions have code {$code}.");
        }
        $codeMatch = $byCode->first();

        // Only compare sibling names. Permit a legacy root-level state to be attached to India.
        $candidates = DB::table('regions as r')
            ->join('region_translations as t', 't.region_id', '=', 'r.id')
            ->where('r.region_type', $type)->where('t.locale', 'en')
            ->where(function ($q) use ($type, $parent) {
                $q->where('r.parent_id', $parent);
                if ($type === 'state') {
                    $q->orWhereNull('r.parent_id');
                }
            })
            ->select('r.*', 't.name as english_name')->get()
            ->filter(fn ($r) => $this->normalize($r->english_name) === $this->normalize($en)
                || ($country && in_array($this->normalize($r->english_name), ['bharat', 'republicofindia'], true)))
            ->values();
        if ($candidates->count() > 1 || ($codeMatch && $candidates->isNotEmpty() && (int) $codeMatch->id !== (int) $candidates->first()->id)) {
            throw new RuntimeException("Ambiguous existing region: {$code} {$en}. Resolve manually before retrying.");
        }
        $region = $codeMatch ?? $candidates->first();
        if ($region) {
            $oldParent = $region->parent_id === null ? null : (int) $region->parent_id;
            $attachState = $type === 'state' && $oldParent === null && $parent !== null;
            if (strtolower($region->region_type) !== $type || ($oldParent !== $parent && ! $attachState)) {
                throw new RuntimeException("Existing region has conflicting hierarchy/type: {$code}.");
            }
            $oldCode = trim((string) $region->code);
            if (str_starts_with(strtoupper($oldCode), 'LGD-') && strcasecmp($oldCode, $code) !== 0) {
                throw new RuntimeException("Existing region has another LGD code: {$oldCode} vs {$code}.");
            }
            $id = (int) $region->id;
            if (isset($this->matched[$id])) {
                throw new RuntimeException("Database region {$id} matched more than one source record.");
            }
            if ($oldCode !== '' && strcasecmp($oldCode, $code) !== 0) {
                $this->report['legacy_codes_preserved'][] = ['id' => $id, 'old_code' => $oldCode, 'lgd_code' => $code, 'name' => $en];
            }
            $this->matched[$id] = true;
            $this->report['reused']++;

            return $id;
        }

        $id = (int) DB::table('regions')->insertGetId([
            'parent_id' => $parent, 'code' => $code, 'region_type' => $type,
            'latitude' => null, 'longitude' => null, 'is_active' => true,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('region_translations')->insert([
            ['region_id' => $id, 'locale' => 'en', 'name' => $en, 'created_at' => $now, 'updated_at' => $now],
            ['region_id' => $id, 'locale' => 'hi', 'name' => $hi, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $this->matched[$id] = true;
        $this->report['created']++;
        $this->report['hindi_added']++;

        return $id;
    }
}
