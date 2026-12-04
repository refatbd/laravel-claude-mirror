<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Represents a Claude.ai account credential in the token pool with encrypted storage
 * and atomic slot counters safe for multi-worker PHP-FPM/Octane execution.
 */
class ClaudeMirrorToken extends Model
{
    protected $table = 'claude_mirror_tokens';

    public function getTable(): string
    {
        return (string) config('claude-mirror.storage.tokens_table', $this->table);
    }

    protected $fillable = [
        'name',
        'email',
        'session_key',
        'token_hash',
        'cf_clearance',
        'user_agent',
        'proxy_url',
        'org_id',
        'plan_type',
        'account_meta',
        'status',
        'active_requests',
        'total_requests',
        'consecutive_errors',
        'cooldown_until',
        'last_used_at',
        'last_error',
    ];

    protected $casts = [
        'active_requests' => 'integer',
        'total_requests' => 'integer',
        'consecutive_errors' => 'integer',
        'cooldown_until' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    protected $hidden = [
        'session_key',
        'cf_clearance',
        'proxy_url',
        'account_meta',
    ];

    private function encryptNullable(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return Crypt::encryptString(trim($value));
    }

    private function decryptNullable(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            return $value;
        }
    }

    public function setSessionKeyAttribute(?string $value): void
    {
        $clean = $value !== null ? trim($value) : null;
        $this->attributes['session_key'] = $clean !== null && $clean !== '' ? Crypt::encryptString($clean) : '';
        if ($clean !== null && $clean !== '') {
            $this->attributes['token_hash'] = hash('sha256', $clean);
        }
    }

    public function getSessionKeyAttribute(?string $value): ?string
    {
        return $this->decryptNullable($value);
    }

    public function setCfClearanceAttribute(?string $value): void
    {
        $this->attributes['cf_clearance'] = $this->encryptNullable($value);
    }

    public function getCfClearanceAttribute(?string $value): ?string
    {
        return $this->decryptNullable($value);
    }

    public function setProxyUrlAttribute(?string $value): void
    {
        $this->attributes['proxy_url'] = $this->encryptNullable($value);
    }

    public function getProxyUrlAttribute(?string $value): ?string
    {
        return $this->decryptNullable($value);
    }

    public function setAccountMetaAttribute(mixed $value): void
    {
        if ($value === null || $value === []) {
            $this->attributes['account_meta'] = null;
            return;
        }

        $json = is_string($value) ? $value : json_encode($value);
        $this->attributes['account_meta'] = Crypt::encryptString((string) $json);
    }

    /**
     * @return array<string, mixed>
     */
    public function getAccountMetaAttribute(?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $decoded = json_decode($this->decryptNullable($value) ?? '', true);
        return is_array($decoded) ? $decoded : [];
    }

    public function isHealthy(): bool
    {
        if (in_array($this->status, ['disabled', 'expired'], true)) {
            return false;
        }

        if ($this->cooldown_until && $this->cooldown_until->isFuture()) {
            return false;
        }

        return !empty($this->session_key);
    }

    public function tryAcquireSlot(?int $maxConcurrent): bool
    {
        $now = Carbon::now();

        $affected = static::whereKey($this->getKey())
            ->whereIn('status', ['active', 'cooldown'])
            ->where(function ($q) use ($now): void {
                $q->whereNull('cooldown_until')
                    ->orWhere('cooldown_until', '<=', $now);
            })
            ->when($maxConcurrent !== null, fn ($query) => $query->where('active_requests', '<', $maxConcurrent))
            ->update([
                'active_requests' => DB::raw('active_requests + 1'),
                'status' => 'active',
                'cooldown_until' => null,
                'last_used_at' => $now,
            ]);

        if ($affected !== 1) {
            return false;
        }

        $this->refresh();
        return true;
    }

    public function releaseSlot(bool $success = true, ?int $cooldownSeconds = null, ?string $errorMessage = null): void
    {
        $updates = [
            'active_requests' => DB::raw('CASE WHEN active_requests > 0 THEN active_requests - 1 ELSE 0 END'),
            'total_requests' => DB::raw('total_requests + 1'),
        ];

        if ($success) {
            $updates['consecutive_errors'] = 0;
            $updates['last_error'] = null;
            $updates['status'] = 'active';
            $updates['cooldown_until'] = null;
        } else {
            $updates['consecutive_errors'] = DB::raw('consecutive_errors + 1');
            if ($errorMessage !== null && $errorMessage !== '') {
                $updates['last_error'] = mb_strimwidth($errorMessage, 0, 500, '…');
            }
            if ($cooldownSeconds !== null && $cooldownSeconds > 0) {
                $updates['status'] = 'cooldown';
                $updates['cooldown_until'] = Carbon::now()->addSeconds($cooldownSeconds);
            }
        }

        static::whereKey($this->getKey())->update($updates);
        $this->refresh();
    }
}
