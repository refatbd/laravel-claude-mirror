<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;

/**
 * Re-probes stored Claude accounts against /api/organizations to refresh orgs, plans, and cooldowns.
 */
class ProbeTokensCommand extends Command
{
    protected $signature = 'claude-mirror:tokens:probe {--id= : Probe only a specific token ID}';

    protected $description = 'Verify stored Claude sessionKey tokens against /api/organizations and update health status';

    public function handle(ClaudeClient $client, FailureTracker $failures): int
    {
        $id = $this->option('id');
        $query = ClaudeMirrorToken::orderBy('id');
        if ($id !== null && $id !== '') {
            $query->whereKey((int) $id);
        }

        $tokens = $query->get();
        if ($tokens->isEmpty()) {
            $this->warn('No matching Claude tokens found.');
            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($tokens as $token) {
            try {
                $orgs = $client->fetchOrganizations(
                    (string) $token->session_key,
                    $token->cf_clearance,
                    $token->user_agent,
                    $token->proxy_url
                );
                $preferred = $client->selectPreferredOrganization($orgs);
                $meta = $token->account_meta;
                $meta['organizations'] = $orgs;
                $token->account_meta = $meta;
                if (!$token->org_id && $preferred) {
                    $token->org_id = (string) ($preferred['uuid'] ?? '');
                }
                if ($preferred) {
                    $token->plan_type = $client->inferPlanType($preferred);
                }
                $token->status = 'active';
                $token->consecutive_errors = 0;
                $token->cooldown_until = null;
                $token->last_error = null;
                $token->save();
                $this->info("#{$token->id} ({$token->name}): OK (" . count($orgs) . ' orgs)');
            } catch (\Throwable $e) {
                $failed++;
                $safe = $failures->redactSecrets($e->getMessage());
                $token->status = 'cooldown';
                $token->cooldown_until = now()->addSeconds((int) config('claude-mirror.pool.cooldown_seconds', 60));
                $token->last_error = $safe;
                $token->save();
                $this->error("#{$token->id} ({$token->name}): FAILED - {$safe}");
            }
        }

        return $failed > 0 && $failed === $tokens->count() ? self::FAILURE : self::SUCCESS;
    }
}
