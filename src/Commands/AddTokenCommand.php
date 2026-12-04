<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenInputParser;

class AddTokenCommand extends Command
{
    protected $signature = 'claude-mirror:token-add {session_key : Raw sk-ant-sid... key, Cookie string, or JSON export} {--name= : Friendly label} {--proxy= : Optional proxy URL} {--skip-verify : Save without calling /api/organizations}';

    protected $description = 'Add a Claude.ai sessionKey into the encrypted token pool';

    public function handle(ClaudeTokenInputParser $parser, ClaudeClient $client): int
    {
        try {
            $parsed = $parser->parse((string) $this->argument('session_key'));
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $orgId = $parsed['org_id'];
        $planType = 'free';
        $meta = [];

        if (!$this->option('skip-verify')) {
            try {
                $orgs = $client->fetchOrganizations(
                    $parsed['session_key'],
                    $parsed['cf_clearance'],
                    null,
                    $this->option('proxy') ? (string) $this->option('proxy') : null
                );
                $preferred = $client->selectPreferredOrganization($orgs);
                if ($preferred) {
                    $orgId = (string) ($preferred['uuid'] ?? $orgId);
                    $planType = $client->inferPlanType($preferred);
                }
                $meta['organizations'] = $orgs;
            } catch (\Throwable $e) {
                $this->error('Verification failed: ' . $e->getMessage());
                return self::FAILURE;
            }
        }

        $hash = hash('sha256', $parsed['session_key']);
        $token = ClaudeMirrorToken::updateOrCreate(
            ['token_hash' => $hash],
            [
                'name' => $this->option('name') ?: 'CLI Claude Session',
                'session_key' => $parsed['session_key'],
                'cf_clearance' => $parsed['cf_clearance'],
                'proxy_url' => $this->option('proxy') ? (string) $this->option('proxy') : null,
                'org_id' => $orgId,
                'plan_type' => $planType,
                'account_meta' => $meta,
                'status' => 'active',
                'consecutive_errors' => 0,
                'last_error' => null,
            ]
        );

        $this->info("Saved Claude token #{$token->id} (org: " . ($token->org_id ?: 'unresolved') . ", plan: {$token->plan_type}).");
        return self::SUCCESS;
    }
}
