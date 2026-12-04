<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TABLES = ['farm_soil_assessment_drafts', 'farm_soil_assessments', 'farm_soil_profiles'];

    public function up(): void
    {
        $tables = array_values(array_filter(self::TABLES, fn (string $table): bool => Schema::hasTable($table)));
        if ($tables === []) {
            return;
        }
        foreach (['soil_assessment_types', 'soil_assessment_type_translations', 'farmer_soil_assessments', 'farmer_soil_assessment_results'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException('Create the normalized Soil Assessment tables before retiring legacy storage.');
            }
        }
        $this->ensureNoExternalReferences();
        $hasData = collect($tables)->contains(fn (string $table): bool => DB::table($table)->exists());
        if ($hasData) {
            if (! app()->runningUnitTests() && ! app()->isDownForMaintenance()) {
                throw new RuntimeException('Run php artisan down, then php artisan migrate, then php artisan up to retire populated Soil Assessment tables safely.');
            }
            if (count($tables) !== count(self::TABLES)
                || Artisan::call('soil-assessments:migrate', ['--verify' => true, '--allow-updated-drafts' => true]) !== 0) {
                throw new RuntimeException('Legacy Soil Assessment verification failed. Run soil-assessments:migrate --verify --allow-updated-drafts for details.');
            }
            $this->archive($tables, Artisan::output());
        }
        foreach ($tables as $table) {
            Schema::drop($table);
        }
    }

    private function ensureNoExternalReferences(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $database = DB::connection()->getDatabaseName();
            $references = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->where('REFERENCED_TABLE_SCHEMA', $database)->whereIn('REFERENCED_TABLE_NAME', self::TABLES)
                ->get(['TABLE_SCHEMA', 'TABLE_NAME']);
            foreach ($references as $reference) {
                if ($reference->TABLE_SCHEMA !== $database || ! in_array($reference->TABLE_NAME, self::TABLES, true)) {
                    throw new RuntimeException('An external foreign key still references legacy Soil Assessment storage.');
                }
            }

            return;
        }
        foreach (Schema::getTables() as $table) {
            if (in_array($table['name'], self::TABLES, true)) {
                continue;
            }
            foreach (Schema::getForeignKeys($table['name']) as $foreignKey) {
                if (in_array($foreignKey['foreign_table'] ?? null, self::TABLES, true)) {
                    throw new RuntimeException('An external foreign key still references legacy Soil Assessment storage.');
                }
            }
        }
    }

    private function archive(array $tables, string $verification): void
    {
        $archive = ['created_at' => now()->toISOString(), 'database' => DB::connection()->getDatabaseName(),
            'verification' => json_decode($verification, true, flags: JSON_THROW_ON_ERROR), 'tables' => []];
        foreach ($tables as $table) {
            $definition = DB::getDriverName() === 'sqlite'
                ? DB::selectOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])->sql
                : array_values((array) DB::selectOne('SHOW CREATE TABLE `'.$table.'`'))[1];
            $archive['tables'][$table] = ['create_sql' => $definition, 'rows' => DB::table($table)->orderBy('id')->get()->all()];
        }
        $path = 'soil-assessment-retirement/'.now()->format('Ymd_His').'-'.Str::uuid().'.json';
        $json = json_encode($archive, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $disk = Storage::disk('private');
        if (! $disk->put($path, $json) || ! hash_equals(hash('sha256', $json), hash('sha256', $disk->get($path)))) {
            throw new RuntimeException('Unable to save the private legacy Soil Assessment backup; no tables were removed.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Legacy Soil Assessment retirement is irreversible. Restore the private schema/data backup through an explicit recovery plan.');
    }
};
