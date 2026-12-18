<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\ConfigurationUrlParser;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Feature tests render the root Blade view; they must not depend on
        // a built Vite manifest being present in the worktree.
        $this->withoutVite();
    }

    /**
     * Destructive-tooling guard.
     *
     * Laravel calls setUpTraits() right after the application is created and
     * before RefreshDatabase, DatabaseMigrations or DatabaseTruncation touch
     * the database, so this is the one place every test passes through.
     *
     * The guard is deliberately NOT implemented as an override of
     * beforeRefreshingDatabase(): the RefreshDatabase trait declares that
     * method itself, and a trait method used by a test class takes
     * precedence over a method inherited from this base class, so such an
     * override would never run.
     */
    protected function setUpTraits()
    {
        $this->guardTestDatabase();

        return parent::setUpTraits();
    }

    /**
     * Refuse to run against anything but sqlite :memory: or a PostgreSQL
     * database whose name starts with cloudspace_test.
     */
    protected function guardTestDatabase(): void
    {
        [$driver, $database] = static::resolveTestDatabase(
            (array) $this->app['config']->get('database.connections', []),
            (string) $this->app['config']->get('database.default'),
        );

        if (! static::isSafeTestDatabase($driver, $database)) {
            throw new RuntimeException(sprintf(
                'Refusing to run tests against database [%s] on driver [%s]: only sqlite :memory: '
                .'or a PostgreSQL database whose name starts with cloudspace_test may be refreshed. '
                .'Use "composer test".',
                $database ?? 'null',
                $driver ?? 'null',
            ));
        }
    }

    /**
     * Driver and database name the given connection really points at, with
     * a DB_URL-style "url" entry taken into account.
     *
     * @param  array<string, mixed>  $connections
     * @return array{0: string|null, 1: string|null}
     */
    public static function resolveTestDatabase(array $connections, string $default): array
    {
        $config = $connections[$default] ?? null;

        if (! is_array($config)) {
            return [null, null];
        }

        $config = (new ConfigurationUrlParser)->parseConfiguration($config);

        $driver = $config['driver'] ?? null;
        $database = $config['database'] ?? null;

        return [
            is_string($driver) ? $driver : null,
            is_string($database) ? $database : null,
        ];
    }

    public static function isSafeTestDatabase(?string $driver, ?string $database): bool
    {
        return match ($driver) {
            'sqlite' => $database === ':memory:',
            'pgsql' => $database !== null && preg_match('/\Acloudspace_test(_[A-Za-z0-9_]+)?\z/', $database) === 1,
            default => false,
        };
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
