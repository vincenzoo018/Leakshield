<?php

namespace App\Support\LeakShield;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where LeakShield keeps its metadata (scan history, masked findings, alerts, rules, recipients, settings, audit log).
 *
 * By default: TrackNGo's own database (MySQL), in the leakshield_* tables next to TrackNGo's tables.
 * LEAKSHIELD_DB_CONNECTION can point it elsewhere: "leakshield" is an optional separate SQLite file
 * (database/leakshield.sqlite, needs pdo_sqlite), and the tests use the test database this way.
 * User accounts always stay in TrackNGo's database: LeakShield rows refer to them by id only.
 */
class LeakShieldDb
{
    /** The optional separate SQLite connection (config/database.php) */
    public const SQLITE = 'leakshield';

    public static function connection(): string
    {
        return (string) (config('leakshield.database.connection') ?: config('database.default'));
    }

    public static function sqliteAvailable(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    public static function sqlitePath(): string
    {
        return (string) config('database.connections.' . self::SQLITE . '.database');
    }

    public static function usesSqliteFile(): bool
    {
        return self::connection() === self::SQLITE;
    }

    /** When the separate SQLite file was chosen, creates it if missing (so `php artisan migrate` can fill it) */
    public static function prepareSqlite(): void
    {
        if (self::usesSqliteFile() && !is_file(self::sqlitePath())) {
            @mkdir(dirname(self::sqlitePath()), 0775, true);
            touch(self::sqlitePath());
        }
    }

    public static function forget(): void
    {
        DB::purge(self::SQLITE);
    }

    public static function db(): ConnectionInterface
    {
        return DB::connection(self::connection());
    }

    public static function schema(): Builder
    {
        return Schema::connection(self::connection());
    }

    /** "connection.table" for validation rules (exists / unique) */
    public static function table(string $table): string
    {
        return self::connection() . '.' . $table;
    }

    /** Human description for the Settings page, e.g. "MySQL database trackngo" */
    public static function describe(): string
    {
        if (self::usesSqliteFile()) {
            return 'SQLite file ' . self::sqlitePath();
        }
        $config = (array) config('database.connections.' . self::connection(), []);
        $driver = match ($config['driver'] ?? '') {
            'mysql'   => 'MySQL',
            'mariadb' => 'MariaDB',
            'pgsql'   => 'PostgreSQL',
            'sqlite'  => 'SQLite',
            default   => (string) ($config['driver'] ?? self::connection()),
        };

        return "{$driver} database " . ($config['database'] ?? self::connection());
    }

    /** The database engine's name (mysql, sqlite, ...) */
    public static function driver(): string
    {
        return (string) config('database.connections.' . self::connection() . '.driver', '');
    }
}
