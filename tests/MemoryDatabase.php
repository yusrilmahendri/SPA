<?php

namespace Tests;

trait MemoryDatabase
{
    protected function setUpMemoryDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:' || config('database.connections.sqlite.url')) {
            throw new \LogicException('Tests require in-memory SQLite.');
        }
        $this->artisan('migrate')->assertSuccessful();
    }
}
