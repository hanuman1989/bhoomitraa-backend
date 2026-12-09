<?php

use App\Models\AdminUser;
use App\Models\Crop;
use App\Models\CropVariety;
use App\Models\FertilizerRecommendation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

test('simultaneous activation respects defaults and exceptions while rejecting identical applicability on InnoDB', function (bool $exception) {
    if (getenv('FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY') !== '1') {
        $this->markTestSkipped('Set FERTILIZER_RECOMMENDATION_MYSQL_CONCURRENCY=1 to run against an isolated temporary MySQL database.');
    }

    $originalConnection = config('database.default');
    $connection = config('database.connections.mysql');
    $database = 'bhoomitraa_fert_rec_test_'.bin2hex(random_bytes(6));
    $connection['database'] = $database;
    $connection['url'] = null;
    $connection['engine'] = 'InnoDB';
    $server = new PDO('mysql:host='.$connection['host'].';port='.$connection['port'].';charset=utf8mb4',
        $connection['username'], $connection['password'], $connection['options']);
    $server->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $barrier = storage_path('framework/testing/'.$database);
    $workers = [];
    $created = false;

    try {
        $server->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $created = true;
        config()->set('database.connections.fert_rec_concurrency', $connection);
        DB::setDefaultConnection('fert_rec_concurrency');
        /** Clone the deployed schema without records; unrelated historical migrations cannot rebuild it on MariaDB. */
        $source = getenv('FERTILIZER_RECOMMENDATION_SCHEMA_DATABASE') ?: 'bhoomitraa';
        $statement = $server->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?');
        $statement->execute([$source, 'BASE TABLE']);
        $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
        if (! in_array('fertilizer_recommendations', $tables, true)) {
            throw new RuntimeException('Set FERTILIZER_RECOMMENDATION_SCHEMA_DATABASE to an existing project schema.');
        }
        $statement = $server->prepare('SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL');
        $statement->execute([$source]);
        $foreignKeys = $statement->fetchAll(PDO::FETCH_ASSOC);
        $copied = [];
        while (count($copied) < count($tables)) {
            $progress = false;
            foreach (array_diff($tables, $copied) as $table) {
                $dependencies = array_column(array_filter($foreignKeys, fn (array $key): bool => $key['TABLE_NAME'] === $table && $key['REFERENCED_TABLE_NAME'] !== $table), 'REFERENCED_TABLE_NAME');
                if (array_diff($dependencies, $copied) !== []) {
                    continue;
                }
                if (preg_match('/\A[a-zA-Z0-9_]+\z/', $source) !== 1 || preg_match('/\A[a-zA-Z0-9_]+\z/', $table) !== 1) {
                    throw new RuntimeException('Unexpected schema identifier.');
                }
                $definition = $server->query('SHOW CREATE TABLE `'.$source.'`.`'.$table.'`')->fetch(PDO::FETCH_NUM)[1];
                DB::unprepared($definition);
                $copied[] = $table;
                $progress = true;
            }
            if (! $progress) {
                throw new RuntimeException('The source schema has an unsupported cyclic dependency.');
            }
        }
        if (! Schema::hasColumn('fertilizer_recommendations', 'is_verified')) {
            (require database_path('migrations/2026_12_07_103556_upgrade_fertilizer_recommendations_manager.php'))->up();
        }
        if (Schema::hasColumn('fertilizer_recommendation_nutrients', 'soil_test_standard_id')) {
            (require database_path('migrations/2026_12_07_124039_replace_fertilizer_recommendation_standard_id_with_code.php'))->up();
        }
        if (Schema::hasColumn('fertilizer_recommendations', 'recommendation_type')) {
            (require database_path('migrations/2026_12_08_092029_merge_fertilizer_recommendation_guidance.php'))->up();
        }
        if (! is_dir($barrier)) {
            mkdir($barrier, 0700, true);
        }

        $crop = Crop::factory()->published()->create();
        $admin = AdminUser::factory()->superUser()->create();
        $records = FertilizerRecommendation::factory()->for($crop)->verified()->withNutrients()->count(2)->create();
        if ($exception) {
            $records[1]->update(['variety_scope' => 'specific']);
            $records[1]->varieties()->attach(CropVariety::factory()->for($crop)->withNames()->create(['is_active' => true]));
            $records[1]->nutrients()->firstOrFail()->update(['recommended_quantity' => '90']);
        }
        $payload = ['is_active' => true];

        $worker = <<<'PHP'
require $argv[1].'/vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$app = require $argv[1].'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config()->set('database.connections.fert_rec_concurrency', $input['connection']);
Illuminate\Support\Facades\DB::setDefaultConnection('fert_rec_concurrency');
$route = app('router')->getRoutes()->getByName('admin.fertilizer-recommendations.status');
$action = $route->getAction();
unset($action['controller']);
$action['uses'] = function (App\Http\Requests\Admin\UpdateFertilizerRecommendationStatusRequest $request, App\Models\FertilizerRecommendation $fertilizerRecommendation) use ($input) {
    file_put_contents($input['ready'], 'ready');
    $deadline = microtime(true) + 15;
    while (! is_file($input['go'])) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Concurrent request barrier timed out.');
        }
        usleep(10000);
    }
    return app(App\Http\Controllers\Admin\FertilizerRecommendationController::class)->updateStatus($request, $fertilizerRecommendation);
};
$route->setAction($action);
$request = Illuminate\Http\Request::create('/api/admin/fertilizer-recommendations/'.$input['id'].'/status', 'PATCH', server: [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
], content: json_encode($input['payload'], JSON_THROW_ON_ERROR));
$response = $kernel->handle($request);
echo json_encode(['code' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
PHP;

        foreach ([0, 1] as $index) {
            $process = new Process([PHP_BINARY, '-r', $worker, base_path()], base_path(), timeout: 30);
            $process->setInput(json_encode(['connection' => $connection,
                'token' => $admin->createToken('concurrent-'.$index, ['admin'])->plainTextToken,
                'id' => $records[$index]->id, 'payload' => $payload, 'ready' => $barrier.'/ready-'.$index, 'go' => $barrier.'/go'], JSON_THROW_ON_ERROR));
            $process->start();
            $workers[] = $process;
        }
        $deadline = microtime(true) + 20;
        while (! is_file($barrier.'/ready-0') || ! is_file($barrier.'/ready-1')) {
            foreach ($workers as $process) {
                if (! $process->isRunning()) {
                    $this->fail('A concurrent request failed before validation completed: '.$process->getOutput().$process->getErrorOutput());
                }
            }
            if (microtime(true) > $deadline) {
                $this->fail('Concurrent requests did not reach the persistence barrier.');
            }
            usleep(10000);
        }
        file_put_contents($barrier.'/go', 'go');
        $codes = [];
        foreach ($workers as $process) {
            expect($process->wait())->toBe(0, $process->getErrorOutput());
            $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            expect(array_slice(array_keys($result['body']), 0, 4))->toBe(['status', 'data', 'pagination', 'message']);
            $codes[] = $result['code'];
        }
        sort($codes);
        expect($codes)->toBe($exception ? [200, 200] : [200, 422]);
        expect(FertilizerRecommendation::query()->where('crop_id', $crop->id)->where('is_active', true)->count())->toBe($exception ? 2 : 1);
        expect(DB::table('fertilizer_recommendation_regions')->count())->toBe(0);
        expect(DB::table('fertilizer_recommendation_nutrients')->count())->toBe(2);
    } finally {
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        DB::purge('fert_rec_concurrency');
        DB::setDefaultConnection($originalConnection);
        if ($created && preg_match('/\Abhoomitraa_fert_rec_test_[a-f0-9]{12}\z/', $database) === 1) {
            $server->exec('DROP DATABASE `'.$database.'`');
        }
        foreach (['ready-0', 'ready-1', 'go'] as $file) {
            if (is_file($barrier.'/'.$file)) {
                unlink($barrier.'/'.$file);
            }
        }
        if (is_dir($barrier)) {
            rmdir($barrier);
        }
    }
})->with(['identical applicability' => false, 'default and specific exception' => true]);
