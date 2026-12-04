<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;

class HealthCheckCommand extends Command
{
    protected $signature = 'claude-mirror:health';

    protected $description = 'Display Laravel Claude Mirror runtime diagnostics and pool health';

    public function handle(ClaudeTokenPoolManager $pool, DynamicConfigService $dynamic, MirrorCache $cache): int
    {
        $dynamic->ensureApplied();
        $stats = $pool->getPoolStats();

        $this->info('Claude Mirror Status:');
        $this->line('  Transport Driver : ' . config('claude-mirror.transport.driver', 'guzzle'));
        $this->line('  Artifacts Mode   : ' . config('claude-mirror.artifacts.mode', 'subpath'));
        $this->line('  Redis Active     : ' . ($cache->isRedisActive() ? 'yes' : 'no'));
        $this->line("  Tokens           : {$stats['active']} active / {$stats['total']} total ({$stats['cooldown']} cooldown)");

        return self::SUCCESS;
    }
}
