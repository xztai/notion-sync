<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /** Guard the resolved connection before RefreshDatabase can run migrations. */
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = $app->make('db')->connection();

        if (! $app->environment('testing')
            || $connection->getDriverName() !== 'pgsql'
            || ! str_ends_with($connection->getDatabaseName(), '_test')) {
            throw new LogicException('Use APP_ENV=testing and a dedicated PostgreSQL database ending in _test.');
        }

        return $app;
    }
}
