<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any trait refreshes, migrates or truncates the database. Not in
     * beforeRefreshingDatabase(): the traits define that method themselves and would hide it.
     */
    protected function setUpTraits()
    {
        $this->ensureInMemoryDatabase();

        return parent::setUpTraits();
    }

    private function ensureInMemoryDatabase(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException("Tests must use the in-memory SQLite database, not {$connection->getDriverName()} \"{$connection->getDatabaseName()}\". No table was touched.");
        }
    }
}
