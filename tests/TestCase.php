<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Garde-fou : les tests ne tournent que sur la base de test déclarée dans .env.testing.
        if (! app()->environment('testing') || env('BASE_DE_TEST') !== 'oui') {
            throw new RuntimeException('Tests refusés : lancez-les avec .env.testing (APP_ENV=testing et BASE_DE_TEST=oui).');
        }
    }
}
