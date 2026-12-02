<?php

namespace Tests;

use App\Contracts\IdServerConsole;
use App\Contracts\RelayConsole;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * A test must never talk to a real hbbs or hbbr listening on this machine:
     * both consoles are down unless the test binds a fake.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $down = new class implements IdServerConsole, RelayConsole
        {
            public function command(string $command): ?string
            {
                return null;
            }
        };
        $this->app->instance(IdServerConsole::class, $down);
        $this->app->instance(RelayConsole::class, $down);
    }

    /**
     * RefreshDatabase may use only in-memory SQLite or an explicitly named MySQL/MariaDB test database.
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        if (config("database.connections.{$connection}.url")) {
            throw new RuntimeException('An explicit database URL is forbidden during tests.');
        }
        $database = (string) config("database.connections.{$connection}.database");

        if (! ($connection === 'sqlite' && $database === ':memory:') && (! in_array($connection, ['mysql', 'mariadb'], true) || ! str_ends_with($database, '_test'))) {
            throw new RuntimeException("Tests need a MySQL/MariaDB database whose name ends in _test, got {$connection}:{$database}.");
        }

        return parent::setUpTraits();
    }
}
