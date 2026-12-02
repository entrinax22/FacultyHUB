<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Boot the app, then refuse to continue unless tests are isolated.
     *
     * Runs before RefreshDatabase, so a cached config (which silently
     * overrides phpunit.xml) can never migrate:fresh the development DB.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        $this->ensureIsolatedTestDatabase($app);

        return $app;
    }

    private function ensureIsolatedTestDatabase(Application $app): void
    {
        $connection = $app['config']->get('database.default');
        $driver = $app['config']->get("database.connections.{$connection}.driver");
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        $problems = array_filter([
            $app->configurationIsCached()
                ? 'configuration is cached (run `php artisan config:clear`)'
                : null,
            $app->environment('testing')
                ? null
                : "APP_ENV is [{$app->environment()}], expected [testing]",
            $driver === 'sqlite'
                ? null
                : "database driver is [{$driver}], expected [sqlite]",
            $driver === 'sqlite' && $database !== ':memory:'
                ? "sqlite database is [{$database}], expected [:memory:]"
                : null,
        ]);

        if ($problems !== []) {
            throw new RuntimeException(
                'Refusing to run tests against a non-isolated database: '
                .implode('; ', $problems).'.'
            );
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
