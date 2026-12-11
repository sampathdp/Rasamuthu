<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Migrates + seeds the isolated test database once per run; each test runs inside a
 * transaction that is rolled back.
 */
trait UsesSeededDatabase
{
    use RefreshDatabase;

    protected bool $seed = true;
}
