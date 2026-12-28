<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;

/** Tests run in the database playsphere_admin_test. Each one undoes its own changes, nothing is ever emptied. */
abstract class TestCase extends BaseTestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();
        // tests do not need the built CSS and JavaScript
        $this->withoutVite();
    }

    /** Adds missing tables once per run, before the first test starts its transaction. */
    protected function setUpTraits(): array
    {
        if (! self::$migrated) {
            Artisan::call('migrate', ['--force' => true]);
            self::$migrated = true;
        }

        return parent::setUpTraits();
    }
}
