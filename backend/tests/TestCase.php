<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests may migrate, truncate and seed the database. Refuse to run against anything that
     * is not an isolated test database (name must end with "_test").
     */
    protected function setUpTraits()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');
        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Refusing to run tests against database [{$database}]: test database names must end with _test.");
        }

        return parent::setUpTraits();
    }
}
