<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;

class HealthCheckCommand extends Command
{
    protected $signature = 'claude-mirror:health {--json : Output full diagnostics as JSON}';

    protected $description = 'Display Laravel Claude Mirror runtime diagnostics and pool health';

    public function handle(ClaudeTokenPoolManager $pool, DynamicConfigService $dynamic, MirrorCache $cache): int
    {
        $dynamic->ensureApplied();
        $stats = $pool->getPoolStats();
        $cacheDiag = $cache->diagnostics();
        $dynState = $dynamic->publicState();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => true,
                'upstream' => (string) config('claude-mirror.upstream', 'https://claude.ai'),
                'transport' => $dynState['transport'],
                'artifacts' => $dynState['artifacts'],
                'cache' => $cacheDiag,
                'pool' => $stats,
                'overrides_active' => $dynState['overrides_active'],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }

        $this->info('Claude Mirror Status:');
        $this->table(['Check', 'Value'], [
            ['Upstream URL', (string) config('claude-mirror.upstream', 'https://claude.ai')],
            ['PHP Runtime / SAPI', PHP_VERSION . ' (' . PHP_SAPI . ')'],
            ['Server Platform', (string) ($dynState['server']['platform'] ?? 'auto')],
            ['Transport Driver', (string) config('claude-mirror.transport.driver', 'guzzle')],
            ['Artifacts Mode', (string) config('claude-mirror.artifacts.mode', 'subpath')],
            ['Pool Strategy', (string) ($dynState['pool']['strategy'] ?? 'least_busy')],
            ['Redis Mode', (string) ($cacheDiag['redis_mode'] ?? 'auto') . ' (client: ' . ($cacheDiag['redis_client'] ?? 'auto') . ')'],
            ['Cache Driver', ($cacheDiag['redis_active'] ?? false) ? 'Active Redis (' . $cacheDiag['driver'] . ')' : 'Fallback (' . ($cacheDiag['driver'] ?? 'array') . ')'],
            ['Distributed Locks', ($cacheDiag['locks_supported'] ?? false) ? 'Supported' : 'Basic'],
            ['Dynamic DB Overrides', (string) ($dynState['overrides_active'] ?? 0) . ' active'],
            ['Tokens', "{$stats['active']} active / {$stats['total']} total ({$stats['cooldown']} cooldown)"],
            ['Active Requests', (string) $stats['active_requests'] . ' (lifetime: ' . ($stats['total_requests'] ?? 0) . ')'],
        ]);

        return self::SUCCESS;
    }
}
