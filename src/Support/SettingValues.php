<?php

namespace Rishadblack\SyllooPosCore\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Rishadblack\SyllooPosCore\Models\Setting;

/**
 * The saved till settings, read from the database once per request or queue job instead of once per question
 * ({@see Setting::valueOf()}). Read again after any write to the table (a model, a query or a rollback: the core's
 * service provider listens for them), at the start of every queue job, and, for a process that lives long (the
 * Android till, a worker), as soon as another connection wrote to the SQLite file.
 */
class SettingValues
{
    /** @var array<string, string|null>|null */
    private ?array $values = null;

    private ?int $databaseVersion = null;

    /**
     * Every saved setting by parameter (a parameter without a row is missing).
     *
     * @return array<string, string|null>
     */
    public function all(): array
    {
        $connection = Setting::query()->getConnection();
        $version = $connection instanceof Connection ? $this->versionOf($connection) : null;

        if ($this->values === null || $version !== $this->databaseVersion) {
            $this->values = Setting::query()->toBase()->pluck('value', 'parameter')->all();
            $this->databaseVersion = $version;
        }

        return $this->values;
    }

    public function forget(): void
    {
        $this->values = null;
    }

    /**
     * Forget the values when the query wrote to the settings table (or created, changed or dropped it).
     */
    public function forgetAfter(QueryExecuted $query): void
    {
        if ($this->values !== null && str_contains($query->sql, 'settings') && stripos(ltrim($query->sql), 'select') !== 0) {
            $this->forget();
        }
    }

    /**
     * SQLite's own counter of changes made by other connections: no table is read for it.
     */
    private function versionOf(Connection $connection): ?int
    {
        if ($connection->getDriverName() !== 'sqlite') {
            return null;
        }

        $version = $connection->getPdo()->query('PRAGMA data_version');

        return $version === false ? null : (int) $version->fetchColumn();
    }
}
