<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Persistent key/value store for dynamic Claude Mirror runtime settings and diagnostics.
 */
class ClaudeMirrorSetting extends Model
{
    protected $table = 'claude_mirror_settings';

    public function getTable(): string
    {
        return (string) config('claude-mirror.storage.settings_table', $this->table);
    }

    protected $fillable = [
        'key',
        'value',
    ];

    public static function getValue(string $key, mixed $default = null): mixed
    {
        try {
            $row = static::where('key', $key)->first();
            return $row ? $row->value : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    public static function setValue(string $key, mixed $value): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => is_scalar($value) || $value === null ? ($value === null ? null : (string) $value) : json_encode($value)]
        );
    }

    /**
     * @param array<mixed> $default
     * @return array<mixed>
     */
    public static function getJson(string $key, array $default = []): array
    {
        $raw = static::getValue($key);
        if (!is_string($raw) || trim($raw) === '') {
            return $default;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /**
     * @param array<mixed> $value
     */
    public static function setJson(string $key, array $value): void
    {
        static::setValue($key, json_encode($value, JSON_UNESCAPED_SLASHES));
    }
}
