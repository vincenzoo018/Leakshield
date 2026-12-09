<?php

namespace App\Support\LeakShield;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Where LeakShield keeps its metadata (scan history, masked findings, alerts, rules, recipients, settings, audit log):
 * TrackNGo's own database (MySQL), in the leakshield_* tables next to TrackNGo's tables. LEAKSHIELD_DB_CONNECTION
 * can point it at another connection (the tests use the test database this way). User accounts always stay in
 * TrackNGo's database: LeakShield rows refer to them by id only.
 */
class LeakShieldDb
{
    public static function connection(): string
    {
        return (string) (config('leakshield.database.connection') ?: config('database.default'));
    }

    public static function db(): ConnectionInterface
    {
        return DB::connection(self::connection());
    }

    /** "connection.table" for validation rules (exists / unique) */
    public static function table(string $table): string
    {
        return self::connection() . '.' . $table;
    }

    /** The database engine's name (mysql, sqlite, ...) */
    public static function driver(): string
    {
        return (string) config('database.connections.' . self::connection() . '.driver', '');
    }

    /** Human description for the Settings page, e.g. "MySQL database trackngo" */
    public static function describe(): string
    {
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
}
