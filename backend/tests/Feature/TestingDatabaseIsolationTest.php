<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TestingDatabaseIsolationTest extends TestCase
{
    public function test_automated_tests_use_an_in_memory_sqlite_database(): void
    {
        $this->assertSame('testing', app()->environment());

        $this->assertSame('sqlite', config('database.default'));

        $connection = DB::connection();

        $this->assertSame('sqlite', $connection->getDriverName());

        $this->assertSame(':memory:', $connection->getDatabaseName());
    }
}
