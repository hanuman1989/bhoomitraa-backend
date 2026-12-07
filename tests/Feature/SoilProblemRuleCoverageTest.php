<?php

use App\Models\SoilProblemTreatment;
use App\Models\SoilTreatment;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(LazilyRefreshDatabase::class);

require_once __DIR__.'/../SoilProblemRuleFixtures.php';

test('coverage reports problems without rules or actions, waiting and broken rules and unused options', function () {
    $options = ruleOptions();
    ruleOption('soil_texture', 'Other', 'अन्य', ['slug' => 'other']);
    $compaction = ruleProblem(true, 'Soil Compaction');
    $waterlogging = ruleProblem(true, 'Waterlogging');
    $salinity = ruleProblem(true, 'Salinity');
    $crusting = ruleProblem(true, 'Surface Crusting');
    ruleRecord($compaction, ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    (new SoilProblemTreatment)->forceFill(['soil_problem_id' => $compaction->id, 'soil_treatment_id' => SoilTreatment::factory()->published()->create()->id,
        'allowed_evidence' => ['suspected'], 'verification_status' => 'verified', 'is_active' => true])->save();
    ruleRecord($waterlogging, ruleConditions('all', [['all', [$options['runoff']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    $waiting = ruleRecord($salinity, ruleConditions('all', [['all', [$options['hardpan']]]]));
    $broken = ruleRecord($crusting, ruleConditions('all', [['all', [$options['quick']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    ruleRecord($crusting, ruleConditions('all', [['all', [$options['sand']]]]), ['verification_status' => 'outdated']);
    $options['quick']->update(['status' => false]);

    $response = $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/coverage')->assertOk();

    expect(array_keys($response->json()))->toBe(['status', 'data', 'pagination', 'message'])
        ->and(array_column($response->json('data.problems_without_active_rule'), 'pending_rule_count', 'name'))
        ->toBe(['Salinity' => 1, 'Surface Crusting' => 0])
        ->and($response->json('data.findings_without_action.available'))->toBeTrue()
        ->and(array_column($response->json('data.findings_without_action.items'), 'id'))->toBe([$waterlogging->id])
        ->and(array_column($response->json('data.waiting_verification'), 'id'))->toBe([$waiting->id])
        ->and($response->json('data.waiting_verification.0.expression.en'))->toBe('Subsoil Hardpan')
        ->and(array_column($response->json('data.broken_references'), 'id'))->toBe([$broken->id])
        ->and($response->json('data.broken_references.0.warnings'))->toBe(['Option “Dries Quickly” is inactive.'])
        ->and(array_column($response->json('data.unused_options'), 'name'))->toBe(['Loam', 'Sand'])
        ->and($response->json('data.counts'))->toBe(['problems_without_active_rule' => 2, 'findings_without_action' => 1,
            'waiting_verification' => 1, 'broken_references' => 1, 'unused_options' => 2])
        ->and($response->json('data.total_gaps'))->toBe(5);
});

test('coverage marks the action section unavailable when the treatment mapping table is missing', function () {
    $options = ruleOptions();
    ruleRecord(ruleProblem(), ruleConditions('all', [['all', [$options['hard']]]]), ['verification_status' => 'verified', 'is_active' => true]);
    Schema::drop('soil_problem_treatments');

    $this->withToken(ruleAdminToken())->getJson(SOIL_PROBLEM_RULES_URL.'/coverage')->assertOk()
        ->assertJsonPath('data.findings_without_action', ['available' => false, 'items' => []])
        ->assertJsonPath('data.counts.findings_without_action', 0)
        ->assertJsonPath('data.problems_without_active_rule', []);
});
