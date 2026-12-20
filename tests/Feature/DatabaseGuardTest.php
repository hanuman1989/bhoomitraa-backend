<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The host does not exist, and migrating is replaced, so this can never reach a real server. */
test('a connection other than in-memory SQLite is refused before migrating', function (string $trait) {
    config([
        'database.default' => 'guard_test',
        'database.connections.guard_test' => ['driver' => 'mysql', 'host' => 'guard-test.invalid', 'port' => 1,
            'database' => 'guard_test', 'username' => '', 'password' => '', 'prefix' => ''],
    ]);
    $case = $trait === 'RefreshDatabase'
        ? new class('guard') extends TestCase
        {
            use RefreshDatabase;

            public bool $migrated = false;

            protected function refreshTestDatabase(): void
            {
                $this->migrated = true;
            }
        }
    : new class('guard') extends TestCase
    {
        use DatabaseMigrations;

        public bool $migrated = false;

        protected function refreshTestDatabase(): void
        {
            $this->migrated = true;
        }
    };
    $boot = function (Application $app): void {
        $this->app = $app;
        $this->setUpTraits();
    };

    expect(fn () => $boot->call($case, $this->app))->toThrow(RuntimeException::class, 'No table was touched');
    expect($case->migrated)->toBeFalse();
})->with(['RefreshDatabase', 'DatabaseMigrations']);
