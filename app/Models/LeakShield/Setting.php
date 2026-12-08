<?php

namespace App\Models\LeakShield;

/** LeakShield settings maintained by the Administrator (key / value). */
class Setting extends LeakShieldModel
{
    protected $table = 'leakshield_settings';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by'];

    public const DEFAULTS = [
        // Email alerts to the configured recipients (TrackNGo email must be on too: TRACKNGO_EMAIL_ENABLED)
        'email_alerts_enabled'    => '1',
        // Folders with an hourly / daily / weekly schedule are scanned by the scheduler
        'scheduled_scans_enabled' => '1',
        // Scan history and its masked findings are kept this many days (alerts and the audit log are kept)
        'retention_days'          => '180',
        // Daily backup of the metadata database (the server is a single point of failure)
        'backups_enabled'         => '1',
        'backups_keep'            => '14',
        // Weekly masked report exports (CSV) kept on the server
        'scheduled_reports_enabled' => '1',
        // Demo accounts listed on the login page until their passwords are changed: JSON [{user_id, fingerprint}]
        'demo_accounts'           => '[]',
    ];

    public static function get(string $key): ?string
    {
        return static::query()->whereKey($key)->value('value') ?? (self::DEFAULTS[$key] ?? null);
    }

    public static function flag(string $key): bool
    {
        return (bool) (int) static::get($key);
    }

    public static function put(string $key, mixed $value, ?int $userId = null): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value, 'updated_by' => $userId]);
    }

    /** @return array<string, string> */
    public static function allValues(): array
    {
        return array_merge(self::DEFAULTS, static::query()->pluck('value', 'key')->all());
    }
}
