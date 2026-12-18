<?php

namespace Tests\Unit;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * The guard in Tests\TestCase must stop a run before any migration when the
 * default connection is not sqlite :memory: or a cloudspace_test* PostgreSQL
 * database, for example when phpunit.pgsql.xml is used without
 * scripts/test-pgsql.sh and DB_DATABASE falls back to the value in .env.
 *
 * This class does not use RefreshDatabase itself; the unsafe configurations
 * below point at a closed port, so a missing guard shows up as a connection
 * error instead of touching a real database.
 */
class TestDatabaseGuardTest extends TestCase
{
    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: bool}>
     */
    public static function databases(): array
    {
        return [
            'sqlite in memory' => ['sqlite', ':memory:', true],
            'sqlite file' => ['sqlite', '/var/www/database/database.sqlite', false],
            'sqlite empty name' => ['sqlite', '', false],
            'pgsql per-worktree test database' => ['pgsql', 'cloudspace_test_0123456789ab', true],
            'pgsql plain test database' => ['pgsql', 'cloudspace_test', true],
            'pgsql development database' => ['pgsql', 'cloudspace', false],
            'pgsql production-like name' => ['pgsql', 'cloudspace_production', false],
            'pgsql name that only contains the prefix' => ['pgsql', 'my_cloudspace_test_db', false],
            'pgsql name that continues the word' => ['pgsql', 'cloudspace_testing', false],
            'pgsql name with trailing garbage' => ['pgsql', "cloudspace_test_a\ncloudspace", false],
            'pgsql staging database' => ['pgsql', 'cloudspace_staging', false],
            'pgsql e2e database' => ['pgsql', 'cloudspace_e2e', false],
            'pgsql without a name' => ['pgsql', null, false],
            'mysql' => ['mysql', 'cloudspace_test_x', false],
            'unknown connection' => [null, null, false],
        ];
    }

    #[DataProvider('databases')]
    public function test_only_sqlite_memory_and_cloudspace_test_databases_are_safe(?string $driver, ?string $database, bool $safe): void
    {
        $this->assertSame($safe, TestCase::isSafeTestDatabase($driver, $database));
    }

    public function test_the_database_named_by_a_connection_url_is_the_one_that_counts(): void
    {
        $connections = [
            'pgsql' => [
                'driver' => 'pgsql',
                'url' => 'postgresql://someone:secret@127.0.0.1:5432/cloudspace',
                'database' => 'cloudspace_test_decoy',
            ],
        ];

        $this->assertSame(['pgsql', 'cloudspace'], TestCase::resolveTestDatabase($connections, 'pgsql'));
        $this->assertSame([null, null], TestCase::resolveTestDatabase($connections, 'missing'));
    }

    public function test_the_suite_itself_runs_on_a_safe_database(): void
    {
        [$driver, $database] = TestCase::resolveTestDatabase(
            config('database.connections'),
            config('database.default'),
        );

        $this->assertTrue(TestCase::isSafeTestDatabase($driver, $database));
    }

    public function test_the_guard_is_wired_into_the_trait_setup_of_every_test(): void
    {
        // A trait method beats an inherited one, so the guard must not rely
        // on a hook that RefreshDatabase or DatabaseMigrations declare.
        foreach ([$this->refreshDatabaseProbe(), $this->databaseMigrationsProbe()] as $probe) {
            $this->assertSame(
                TestCase::class,
                (new ReflectionMethod($probe, 'setUpTraits'))->getDeclaringClass()->getName(),
            );
        }
    }

    public function test_refresh_database_aborts_before_any_migration_on_an_unsafe_database(): void
    {
        $this->assertAbortsBeforeMigrating($this->refreshDatabaseProbe(), 'cloudspace');
    }

    public function test_database_migrations_abort_before_any_migration_on_an_unsafe_database(): void
    {
        $this->assertAbortsBeforeMigrating($this->databaseMigrationsProbe(), 'cloudspace');
    }

    public function test_an_unsafe_sqlite_file_aborts_before_any_migration(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => storage_path('framework/testing/never-created.sqlite'),
        ]);

        $this->assertAbortsBeforeMigrating($this->refreshDatabaseProbe(), null);

        $this->assertFileDoesNotExist(storage_path('framework/testing/never-created.sqlite'));
    }

    /**
     * Runs the real Laravel trait setup of the probe against the current
     * application and expects the guard to stop it first.
     */
    private function assertAbortsBeforeMigrating(object $probe, ?string $pgsqlDatabase): void
    {
        $originalConfig = config('database');
        $originalMigrated = RefreshDatabaseState::$migrated;

        if ($pgsqlDatabase !== null) {
            config([
                'database.default' => 'pgsql',
                'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => '127.0.0.1',
                'database.connections.pgsql.port' => 1,
                'database.connections.pgsql.database' => $pgsqlDatabase,
                'database.connections.pgsql.username' => 'nobody',
                'database.connections.pgsql.password' => '',
            ]);
        }

        // Without the guard the trait would now try to migrate.
        RefreshDatabaseState::$migrated = false;

        $commands = [];
        $connections = [];
        Event::listen(CommandStarting::class, function (CommandStarting $event) use (&$commands) {
            $commands[] = $event->command;
        });
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event) use (&$connections) {
            $connections[] = $event->connectionName;
        });

        $caught = null;

        try {
            $probe->runTraitSetUp($this->app);
        } catch (RuntimeException $e) {
            $caught = $e;
        } finally {
            config(['database' => $originalConfig]);
            RefreshDatabaseState::$migrated = $originalMigrated;
        }

        $this->assertNotNull($caught, 'The guard did not stop the trait setup.');
        $this->assertStringContainsString('Refusing to run tests against database', $caught->getMessage());
        $this->assertSame([], $commands, 'An artisan command ran before the guard stopped the setup.');
        $this->assertSame([], $connections, 'A database connection was opened before the guard stopped the setup.');
    }

    private function refreshDatabaseProbe(): object
    {
        return new class('probe') extends TestCase
        {
            use RefreshDatabase;

            public function runTraitSetUp(Application $app): void
            {
                $this->app = $app;
                $this->setUpTraits();
            }
        };
    }

    private function databaseMigrationsProbe(): object
    {
        return new class('probe') extends TestCase
        {
            use DatabaseMigrations;

            public function runTraitSetUp(Application $app): void
            {
                $this->app = $app;
                $this->setUpTraits();
            }
        };
    }
}
