<?php

use App\Models\KnowledgeSource;
use App\Models\SoilProblem;
use App\Models\SoilProblemRule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('the soil problem rules table enforces JSON, revision and foreign key constraints on isolated MariaDB', function () {
    expect(app()->environment('testing'))->toBeTrue();
    $database = 'bhoomitraa_soil_rule_test_'.bin2hex(random_bytes(6));
    $pattern = '/^bhoomitraa_soil_rule_test_[a-f0-9]{12}$/D';
    expect(preg_match($pattern, $database))->toBe(1);
    $serverConfig = array_replace(config('database.connections.mysql'), ['database' => null, 'url' => null]);
    config(['database.connections.soil_rule_server' => $serverConfig,
        'database.connections.soil_rule_test' => [...$serverConfig, 'database' => $database]]);
    $server = DB::connection('soil_rule_server');
    $original = DB::getDefaultConnection();
    $created = false;
    try {
        $server->statement('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        DB::setDefaultConnection('soil_rule_test');
        foreach (['2026_10_07_071628_create_admin_users_table', '2026_11_01_035933_create_knowledge_sources_table',
            '2026_12_04_130439_create_soil_problems_tables', '2026_12_05_064249_create_soil_problem_rules_table'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        expect(Schema::getColumnListing('soil_problem_rules'))->toHaveCount(13);

        $problem = SoilProblem::factory()->create();
        $source = KnowledgeSource::factory()->create();
        $conditions = ['match' => 'all', 'groups' => [['match' => 'all', 'conditions' => [['source' => 'assessment', 'soil_assessment_type_id' => 6]]]]];
        $rule = SoilProblemRule::factory()->create(['soil_problem_id' => $problem->id, 'source_id' => $source->id, 'conditions' => $conditions]);
        expect($rule->fresh()->conditions)->toBe($conditions);
        DB::table('soil_problem_rules')->where('id', $rule->id)->update(['updated_at' => '2026-12-05 10:15:02.123456']);
        expect($rule->fresh()->updated_at->format('u'))->toBe('123456');

        expect(fn () => DB::table('soil_problem_rules')->where('id', $rule->id)->update(['conditions' => '{not json']))->toThrow(QueryException::class);
        SoilProblemRule::factory()->create(['soil_problem_id' => $problem->id, 'conditions' => $conditions, 'previous_rule_id' => $rule->id, 'version' => 2]);
        expect(fn () => SoilProblemRule::factory()->create(['soil_problem_id' => $problem->id, 'conditions' => $conditions, 'previous_rule_id' => $rule->id, 'version' => 2]))
            ->toThrow(QueryException::class);
        expect(fn () => $problem->delete())->toThrow(QueryException::class);
        expect(fn () => $source->delete())->toThrow(QueryException::class);
        expect(fn () => $rule->delete())->toThrow(QueryException::class);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('soil_rule_test');
        if ($created && preg_match($pattern, $database) === 1) {
            $server->statement('DROP DATABASE '.$database);
        }
        DB::purge('soil_rule_server');
    }
})->skip(fn (): bool => getenv('SOIL_PROBLEM_RULES_MARIADB') !== '1', 'Set SOIL_PROBLEM_RULES_MARIADB=1 to run the isolated native database check.');
