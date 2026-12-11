<?php

namespace App\Services\FlightSearch;

use App\Models\AppSetting;

/**
 * The SerpApi keys, set by an admin on Flight Finder → Settings and stored encrypted (APP_KEY) in app_settings:
 * the main key, and a backup key that searches use when the main one is refused (no searches left this month,
 * hourly limit reached, invalid key). Tests can pass fixed keys instead of the saved ones.
 * A key is never shown in full after it is saved, and never logged.
 */
class SerpApiKeys
{
    public const MAIN = 'main';
    public const BACKUP = 'backup';

    /** key name => app_settings key, in the order searches use them */
    public const SETTINGS = [
        self::MAIN   => 'flight_finder.serpapi_key',
        self::BACKUP => 'flight_finder.serpapi_backup_key',
    ];

    public const LABELS = [
        self::MAIN   => 'Main key',
        self::BACKUP => 'Backup key',
    ];

    /** @var array<string, ?string>|null */
    private $fixed;

    /** @param  array<string, ?string>|null  $fixed  name => key instead of the saved keys (tests) */
    public function __construct(?array $fixed = null)
    {
        $this->fixed = $fixed;
    }

    /** @return array<string, string> name => key, main first; only the keys that are set */
    public function all(): array
    {
        $keys = [];
        foreach (array_keys(self::SETTINGS) as $name) {
            $key = $this->get($name);
            if ($key !== null) {
                $keys[$name] = $key;
            }
        }

        return $keys;
    }

    public function get(string $name): ?string
    {
        if (!isset(self::SETTINGS[$name])) {
            return null;
        }
        $value = $this->fixed !== null ? ($this->fixed[$name] ?? null) : AppSetting::getSecret(self::SETTINGS[$name]);
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public function any(): bool
    {
        return $this->all() !== [];
    }

    public static function save(string $name, ?string $key): void
    {
        $key = $key === null ? null : trim($key);
        AppSetting::setSecret(self::SETTINGS[$name], $key === '' ? null : $key);
    }

    /** The last 4 characters of a key ("3f9a"): enough to tell two keys apart, never the key itself. */
    public static function hint(?string $key): ?string
    {
        return $key !== null && strlen($key) >= 12 ? substr($key, -4) : null;
    }
}
