<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['db']->connection();

        self::assertSafeTestDatabase(
            $connection->getDriverName(),
            $connection->getDatabaseName(),
        );

        return $app;
    }

    public static function assertSafeTestDatabase(string $driver, string $database): void
    {
        if ($driver === 'mysql' && ! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests against MySQL database [{$database}]; the database name must end with _test."
            );
        }
    }
}
