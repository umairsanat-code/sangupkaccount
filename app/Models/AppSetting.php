<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * Key/value settings that admins change inside the app (e.g. PNR alert settings).
 */
class AppSetting extends Model
{
    protected $table = 'app_settings';
    protected $fillable = ['key', 'value'];

    /** @var array<string, string|null>|null per-request cache */
    private static $cache = null;

    public static function get(string $key, $default = null)
    {
        if (self::$cache === null) {
            self::$cache = static::query()->pluck('value', 'key')->all();
        }

        $value = self::$cache[$key] ?? null;

        return ($value === null || $value === '') ? $default : $value;
    }

    public static function set(string $key, $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => $value]);
        self::$cache = null;
    }

    /** For secrets (API tokens): stored encrypted with the APP_KEY. */
    public static function getSecret(string $key): ?string
    {
        $value = static::get($key);
        if ($value === null) {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $e) {
            return null; // APP_KEY changed: treat as not set
        }
    }

    public static function setSecret(string $key, ?string $value): void
    {
        static::set($key, $value === null || $value === '' ? null : Crypt::encryptString($value));
    }

    public static function flushCache(): void
    {
        self::$cache = null;
    }
}
