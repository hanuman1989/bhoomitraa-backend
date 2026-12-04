<?php

namespace App\Console\Commands;

use App\Models\FarmerSoilAssessment;
use App\Models\SoilAssessmentType;
use Carbon\CarbonImmutable;
use Database\Seeders\SoilAssessmentTypeSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

class MigrateSoilAssessments extends Command
{
    protected $signature = 'soil-assessments:migrate {--apply : Import after a successful preflight} {--verify : Compare imported records without writing} {--allow-updated-drafts : During verification, preserve newer imported drafts and their completions}';

    protected $description = 'Audit and backfill legacy Soil Assessment history and drafts without changing legacy records';

    private array $report = [];

    public function handle(): int
    {
        $this->report = ['mode' => $this->option('apply') ? 'apply' : ($this->option('verify') ? 'verify' : 'dry_run'),
            'counts' => [], 'mappings' => ['assessments' => [], 'profiles' => [], 'drafts' => []], 'conflicts' => [], 'warnings' => []];
        if ($this->option('allow-updated-drafts') && (! $this->option('verify') || $this->option('apply'))) {
            $this->report['conflicts'][] = ['reason' => 'updated_drafts_allowed_only_for_read_only_verification'];

            return $this->finish(self::FAILURE);
        }
        foreach (['farm_soil_profiles', 'farm_soil_assessments', 'farm_soil_assessment_drafts', 'farmer_soil_assessments', 'farmer_soil_assessment_results', 'soil_assessment_types'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->report['conflicts'][] = ['table' => $table, 'reason' => 'missing_table'];
            } else {
                $this->report['counts'][$table] = DB::table($table)->count();
            }
        }
        if ($this->report['conflicts'] !== []) {
            return $this->finish(self::FAILURE);
        }
        if ($this->option('apply') && ! app()->runningUnitTests() && ! app()->isDownForMaintenance()) {
            $this->report['conflicts'][] = ['reason' => 'maintenance_mode_required'];

            return $this->finish(self::FAILURE);
        }
        try {
            DB::transaction(function (): void {
                // Maintenance mode is required; the farm locks also serialize with in-flight assessment writes.
                if ($this->option('apply')) {
                    DB::table('farms')->orderBy('id')->lockForUpdate()->pluck('id');
                }
                $candidates = $this->candidates();
                foreach ($candidates as $candidate) {
                    $header = $candidate['header'];
                    $existing = FarmerSoilAssessment::query()->with('results.option')->find($header['id']);
                    $completedDraft = $this->option('allow-updated-drafts') && $existing?->setup_status === 'completed';
                    if ($header['setup_status'] === 'draft' && ! $completedDraft) {
                        $otherDrafts = FarmerSoilAssessment::query()->where('user_id', $header['user_id'])
                            ->where('farm_id', $header['farm_id'])->where('farm_crop_cycle_id', $header['farm_crop_cycle_id'])
                            ->where('setup_status', 'draft')->where('id', '!=', $header['id'])->pluck('id')->all();
                        if ($otherDrafts !== []) {
                            $this->report['conflicts'][] = ['id' => $header['id'], 'target_draft_ids' => $otherDrafts,
                                'reason' => 'existing_target_active_draft_for_context'];
                        }
                    }
                    foreach ($candidate['answers'] as $field => $answer) {
                        $codes = $this->codes($field, $answer);
                        if ((! ($field === 'soil_problems') && is_array($answer))
                            || count($codes) !== count(array_unique($codes))
                            || (count($codes) > 1 && array_intersect(['unknown', 'no_problem'], $codes) !== [])) {
                            $this->report['conflicts'][] = ['id' => $candidate['header']['id'], 'category' => $field, 'reason' => 'invalid_legacy_selection'];
                        }
                        foreach ($codes as $code) {
                            $option = SoilAssessmentType::query()->where('assessment_type', $field)->where('slug', $code)->first();
                            if ($option === null && ! $this->verifiedRetired($field, $code)) {
                                $this->report['conflicts'][] = ['id' => $candidate['header']['id'], 'category' => $field, 'code' => $code, 'reason' => 'unmapped_option'];
                            } elseif ($option === null) {
                                $this->report['warnings'][] = ['category' => $field, 'code' => $code, 'reason' => 'verified_retired_option_imported_as_inactive'];
                            }
                        }
                    }
                    if ($existing !== null && ! $this->matches($existing, $candidate)) {
                        $this->report['conflicts'][] = ['id' => $existing->id, 'reason' => 'target_changed_or_id_collision'];
                    }
                    if ($this->option('verify') && $existing === null) {
                        $this->report['conflicts'][] = ['id' => $candidate['header']['id'], 'reason' => 'not_imported'];
                    }
                }
                if ($this->report['conflicts'] !== [] || ! $this->option('apply')) {
                    return;
                }
                foreach ($candidates as $candidate) {
                    if (FarmerSoilAssessment::query()->whereKey($candidate['header']['id'])->exists()) {
                        continue;
                    }
                    $assessment = new FarmerSoilAssessment;
                    $assessment->forceFill($candidate['header'])->save();
                    foreach ($candidate['answers'] as $field => $answer) {
                        foreach ($this->codes($field, $answer) as $code) {
                            $option = $this->optionFor($field, $code);
                            $special = in_array($code, SoilAssessmentType::SPECIAL, true);
                            $assessment->results()->forceCreate(['assessment_type' => $field,
                                'soil_assessment_type_id' => $special ? null : $option->id, 'other_type' => $special ? $code : null,
                                'created_at' => $candidate['answer_dates'][$field] ?? $candidate['header']['created_at'],
                                'updated_at' => $candidate['answer_dates'][$field] ?? $candidate['header']['updated_at']]);
                        }
                    }
                }
            }, attempts: 3);
        } catch (Throwable $exception) {
            report($exception);
            $this->report['conflicts'][] = ['reason' => 'import_failed_transaction_rolled_back', 'exception' => $exception::class];
        }

        return $this->finish($this->report['conflicts'] === [] ? self::SUCCESS : self::FAILURE);
    }

    private function candidates(): array
    {
        $candidates = [];
        $profiles = DB::table('farm_soil_profiles')->orderBy('id')->get()->keyBy('id');
        $assessments = DB::table('farm_soil_assessments')->orderBy('id')->get();
        $drafts = DB::table('farm_soil_assessment_drafts')->orderBy('id')->get();
        $profileOffset = (int) $assessments->max('id');
        $draftOffset = $profileOffset + (int) $profiles->keys()->max();
        $linkedProfiles = [];
        foreach ($assessments as $old) {
            $profile = $old->farm_soil_profile_id === null ? null : $profiles->get($old->farm_soil_profile_id);
            $header = $this->header($old->id, $old->farm_id, $old->farm_crop_cycle_id, $old->area_scope,
                $this->json($old->area_snapshot), $old->created_at, $old->updated_at, $old->source);
            if ($profile === null && $old->farm_soil_profile_id !== null) {
                $this->report['conflicts'][] = ['assessment_id' => $old->id, 'reason' => 'orphan_profile'];
            }
            if ($profile !== null) {
                $linkedProfiles[$profile->id] = true;
                if ($profile->farm_id !== $old->farm_id || $profile->area_scope !== $old->area_scope
                    || $this->json($profile->area_snapshot) !== $this->json($old->area_snapshot)) {
                    $this->report['conflicts'][] = ['assessment_id' => $old->id, 'profile_id' => $profile->id, 'reason' => 'profile_scope_or_snapshot_mismatch'];
                }
                $this->report['mappings']['profiles'][$profile->id][] = $old->id;
            }
            $answers = [
                'soil_texture' => $profile?->soil_texture, 'soil_color' => $profile?->soil_color, 'water_behavior' => $profile?->water_behavior,
                'crop_performance' => $old->crop_performance, 'soil_moisture' => $old->soil_moisture, 'soil_problems' => $this->json($old->soil_problems),
            ];
            $header += ['setup_status' => 'completed', 'completed_step' => 6, 'assessed_at' => $old->assessed_at,
                'notes' => $old->notes, 'photos' => $this->json($old->photos)];
            $candidates[] = ['header' => $header, 'answers' => $answers, 'answer_dates' => $profile === null ? [] : array_fill_keys(['soil_texture', 'soil_color', 'water_behavior'], $profile->recorded_at)];
            $this->report['mappings']['assessments'][$old->id] = $old->id;
        }
        foreach ($profiles as $old) {
            if (isset($linkedProfiles[$old->id])) {
                continue;
            }
            $snapshot = $this->json($old->area_snapshot);
            $cycleId = $snapshot['source_crop_cycle_id'] ?? null;
            $header = $this->header($profileOffset + $old->id, $old->farm_id, $cycleId, $old->area_scope, $snapshot, $old->created_at, $old->updated_at, $old->source);
            $answers = ['soil_texture' => $old->soil_texture, 'soil_color' => $old->soil_color, 'water_behavior' => $old->water_behavior];
            if (array_filter($answers, fn ($answer): bool => $answer !== null) === []) {
                $this->report['warnings'][] = ['profile_id' => $old->id, 'reason' => 'empty_profile_retained_in_legacy'];

                continue;
            }
            $header += ['setup_status' => 'completed', 'completed_step' => 6, 'assessed_at' => $old->recorded_at, 'notes' => null, 'photos' => null];
            $candidates[] = ['header' => $header, 'answers' => $answers, 'answer_dates' => []];
            $this->report['mappings']['profiles'][$old->id] = [$header['id']];
        }
        $contexts = [];
        foreach ($drafts as $old) {
            if ($old->state === 'finalized') {
                if (! isset($this->report['mappings']['assessments'][$old->final_assessment_id])) {
                    $this->report['conflicts'][] = ['draft_id' => $old->id, 'reason' => 'orphan_finalized_draft'];
                } else {
                    $this->report['mappings']['drafts'][$old->id] = $old->final_assessment_id;
                }

                continue;
            }
            if ($old->state === 'discarded') {
                continue;
            }
            if ($old->state !== 'in_progress') {
                $this->report['conflicts'][] = ['draft_id' => $old->id, 'reason' => 'unsupported_draft_state'];

                continue;
            }
            $payload = $this->json($old->payload) ?? [];
            $activity = $old->farm_crop_activity_id === null ? null : DB::table('farm_crop_activities')->find($old->farm_crop_activity_id);
            if ($old->farm_crop_activity_id !== null && $activity === null) {
                $this->report['conflicts'][] = ['draft_id' => $old->id, 'reason' => 'orphan_activity'];

                continue;
            }
            $farmId = $payload['farm_id'] ?? $old->farm_id;
            $cycleId = $activity?->farm_crop_cycle_id;
            if (($old->farm_id !== null && $old->farm_id !== $farmId)
                || ($payload['farm_crop_cycle_id'] ?? null) !== $cycleId || $old->active_slot !== 1) {
                $this->report['conflicts'][] = ['draft_id' => $old->id, 'reason' => 'inconsistent_legacy_draft_context'];
            }
            $key = $farmId.':'.($cycleId ?? 'farm');
            $contexts[$key][] = $old->id;
            $header = $this->header($draftOffset + $old->id, $farmId, $cycleId, $payload['area_scope'] ?? '',
                $payload['area_snapshot'] ?? null, $old->created_at, $old->updated_at, 'farmer');
            $completed = 0;
            $gap = false;
            foreach (SoilAssessmentType::CATEGORIES as $position => $field) {
                $state = $payload['steps'][$field]['state'] ?? 'not_visited';
                if (in_array($state, ['answered', 'skipped'], true)) {
                    if ($gap) {
                        $this->report['conflicts'][] = ['draft_id' => $old->id, 'category' => $field, 'reason' => 'non_contiguous_legacy_progress'];
                    } else {
                        $completed = $position + 1;
                    }
                    $answer = $payload['answers'][$field] ?? null;
                    if (($state === 'answered' && $answer === null) || ($state === 'skipped' && $answer !== null)) {
                        $this->report['conflicts'][] = ['draft_id' => $old->id, 'category' => $field, 'reason' => 'inconsistent_saved_step'];
                    }
                } else {
                    $gap = true;
                }
            }
            if (isset($payload['selection'])) {
                $this->report['warnings'][] = ['draft_id' => $old->id, 'reason' => 'unsaved_choice_retained_in_legacy_client_must_reselect'];
            }
            $header += ['setup_status' => 'draft', 'completed_step' => $completed, 'assessed_at' => null,
                'notes' => $payload['notes'] ?? null, 'photos' => ($payload['photos'] ?? []) ?: null];
            $candidates[] = ['header' => $header, 'answers' => Arr::only($payload['answers'] ?? [], SoilAssessmentType::CATEGORIES), 'answer_dates' => []];
            $this->report['mappings']['drafts'][$old->id] = $header['id'];
        }
        foreach ($contexts as $context => $ids) {
            if (count($ids) > 1) {
                $this->report['conflicts'][] = ['context' => $context, 'draft_ids' => $ids, 'reason' => 'multiple_active_drafts_for_shared_context'];
            }
        }
        $this->report['candidate_count'] = count($candidates);
        $this->report['expected_results'] = collect($candidates)->sum(fn (array $candidate): int => collect($candidate['answers'])
            ->map(fn ($answer, string $field): int => count($this->codes($field, $answer)))->sum());

        return $candidates;
    }

    private function header(int $id, ?int $farmId, ?int $cycleId, string $scope, ?array $snapshot, string $createdAt, string $updatedAt, string $source): array
    {
        $farm = DB::table('farms')->find($farmId);
        $cycle = $cycleId === null ? null : DB::table('farm_crop_cycles')->find($cycleId);
        if ($farm === null || ! DB::table('users')->where('id', $farm->user_id)->exists()
            || ($cycleId !== null && ($cycle === null || $cycle->farm_id !== $farmId)) || ! in_array($scope, ['farm', 'crop_area'], true)) {
            $this->report['conflicts'][] = ['id' => $id, 'reason' => 'invalid_owner_crop_or_area_context'];
        }

        return ['id' => $id, 'user_id' => $farm?->user_id, 'farm_id' => $farmId, 'crop_id' => $cycle?->crop_id,
            'farm_crop_cycle_id' => $cycle?->id, 'area_scope' => $scope, 'area_snapshot' => $snapshot,
            'source' => $source, 'created_at' => $createdAt, 'updated_at' => $updatedAt];
    }

    private function matches(FarmerSoilAssessment $assessment, array $candidate): bool
    {
        $newerDraft = $this->option('allow-updated-drafts') && $candidate['header']['setup_status'] === 'draft'
            && $assessment->updated_at->greaterThan(CarbonImmutable::parse($candidate['header']['updated_at']));
        if ($newerDraft && $assessment->completed_step < $candidate['header']['completed_step']) {
            return false;
        }
        foreach ($candidate['header'] as $field => $value) {
            if ($newerDraft && in_array($field, ['updated_at', 'setup_status', 'completed_step', 'assessed_at', 'notes', 'photos'], true)) {
                continue;
            }
            $stored = $assessment->getAttribute($field);
            if (in_array($field, ['created_at', 'updated_at', 'assessed_at'], true)) {
                $stored = $stored?->format('Y-m-d H:i:s.u');
                $value = $value === null ? null : CarbonImmutable::parse($value)->format('Y-m-d H:i:s.u');
            }
            if ($stored !== $value) {
                return false;
            }
        }

        if ($newerDraft) {
            $this->report['warnings'][] = ['id' => $assessment->id, 'reason' => 'newer_draft_revision_preserved'];

            return true;
        }

        $answers = array_replace(array_fill_keys(SoilAssessmentType::CATEGORIES, null), $candidate['answers']);

        return $assessment->answers() === $answers;
    }

    private function codes(string $field, mixed $answer): array
    {
        if ($answer === null) {
            return [];
        }
        if ($field === 'soil_problems') {
            return $answer === [] ? ['no_problem'] : (is_array($answer) ? $answer : [$answer]);
        }

        return is_array($answer) ? $answer : [$answer];
    }

    private function verifiedRetired(string $field, string $code): bool
    {
        if (in_array($code, SoilAssessmentTypeSeeder::OPTIONS[$field] ?? [], true)) {
            return false;
        }
        foreach (['en', 'hi'] as $locale) {
            $key = "soil_assessment.options.$field.$code";
            if (__($key, [], $locale) === $key) {
                return false;
            }
        }

        return true;
    }

    private function optionFor(string $field, string $code): SoilAssessmentType
    {
        $option = SoilAssessmentType::query()->where('assessment_type', $field)->where('slug', $code)->first();
        if ($option !== null) {
            return $option;
        }
        if (! $this->verifiedRetired($field, $code)) {
            throw new RuntimeException('An assessment option could not be mapped.');
        }
        $option = SoilAssessmentType::query()->create(['assessment_type' => $field, 'slug' => $code, 'status' => false, 'image' => $field.'_'.$code]);
        foreach (['en', 'hi'] as $locale) {
            $option->translations()->create(['locale' => $locale, 'title' => __("soil_assessment.options.$field.$code", [], $locale)]);
        }

        return $option;
    }

    private function json(?string $value): ?array
    {
        return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    private function finish(int $status): int
    {
        $this->line(json_encode($this->report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $status;
    }
}
