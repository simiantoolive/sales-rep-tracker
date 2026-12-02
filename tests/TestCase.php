<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Boot the application and refuse to continue unless the default
     * connection points at a dedicated "*_test" database. This protects the
     * development database if phpunit.xml is bypassed or config is cached.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests: connection [{$connection}] uses database [{$database}], ".
                'which is not a dedicated *_test database. Run `php artisan config:clear` and check phpunit.xml.'
            );
        }

        return $app;
    }
}
