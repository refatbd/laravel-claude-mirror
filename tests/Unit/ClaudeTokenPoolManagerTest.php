<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeTokenPoolManagerTest extends TestCase
{
    public function test_prefers_chat_capable_pro_or_max_org_over_console_only_org(): void
    {
        $transport = new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                    ['uuid' => 'org-console-1', 'name' => 'Developer API', 'capabilities' => ['api']],
                    ['uuid' => 'org-pro-2', 'name' => 'Tool Pro BD', 'capabilities' => ['chat', 'claude_pro']],
                ], JSON_THROW_ON_ERROR));
            }
        };

        $client = new ClaudeClient($transport);
        $orgs = $client->fetchOrganizations('sk-ant-sid01-test');

        $this->assertCount(2, $orgs);
        $picked = $client->selectPreferredOrganization($orgs);
        $this->assertNotNull($picked);
        $this->assertSame('org-pro-2', $picked['uuid']);
        $this->assertSame('pro', $client->inferPlanType($picked));
    }

    public function test_throws_sanitized_exception_on_empty_orgs_or_cloudflare_block(): void
    {
        $cfTransport = new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(403, ['Content-Type' => ['text/html']], '<html><title>Just a moment...</title></html>');
            }
        };

        $client = new ClaudeClient($cfTransport);

        try {
            $client->fetchOrganizations('sk-ant-sid01-blocked');
            $this->fail('Expected UpstreamRequestException for 403');
        } catch (UpstreamRequestException $e) {
            $this->assertSame(403, $e->getCode());
        }

        $emptyTransport = new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '[]');
            }
        };

        $emptyClient = new ClaudeClient($emptyTransport);
        $this->expectException(UpstreamRequestException::class);
        $emptyClient->fetchOrganizations('sk-ant-sid01-empty');
    }

    public function test_routes_secondary_orgs_from_account_meta_and_scores_billing_type(): void
    {
        $client = $this->app->make(ClaudeClient::class);
        $picked = $client->selectPreferredOrganization([
            ['uuid' => 'org-api', 'capabilities' => ['api']],
            ['uuid' => 'org-max', 'capabilities' => ['chat'], 'billing_type' => 'stripe_max'],
        ]);
        $this->assertSame('org-max', $picked['uuid']);

        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-multi-org',
            'org_id' => 'org-primary',
            'account_meta' => ['organizations' => [
                ['uuid' => 'org-primary', 'name' => 'Primary'],
                ['uuid' => 'org-secondary', 'name' => 'Secondary'],
            ]],
            'status' => 'active',
        ]);

        $pool = $this->app->make(ClaudeTokenPoolManager::class);
        $resolved = $pool->acquire(null, 'org-secondary');
        $this->assertNotNull($resolved);
        $this->assertSame($token->id, $resolved->id);
        $pool->release($resolved, true);
    }

    public function test_token_pool_routes_by_org_id_and_handles_cooldown_failover(): void
    {
        $tokenA = ClaudeMirrorToken::create([
            'name' => 'Account A',
            'session_key' => 'sk-ant-sid01-token-a',
            'org_id' => 'org-a',
            'status' => 'active',
            'active_requests' => 0,
        ]);

        $tokenB = ClaudeMirrorToken::create([
            'name' => 'Account B',
            'session_key' => 'sk-ant-sid01-token-b',
            'org_id' => 'org-b',
            'status' => 'active',
            'active_requests' => 1,
        ]);

        $pool = $this->app->make(ClaudeTokenPoolManager::class);

        // Must pin to org-b even though org-a has fewer active_requests
        $acquiredB = $pool->acquire(null, 'org-b');
        $this->assertNotNull($acquiredB);
        $this->assertSame($tokenB->id, $acquiredB->id);
        $pool->release($acquiredB, true);

        // Preferred token ID works and cooldown triggers failover
        $acquiredA = $pool->acquire((string) $tokenA->id, null);
        $this->assertNotNull($acquiredA);
        $this->assertSame($tokenA->id, $acquiredA->id);

        $pool->release($acquiredA, false, 429, 'Rate limit exceeded');
        $this->assertSame('cooldown', $tokenA->fresh()->status);

        $failover = $pool->acquire(null, null);
        $this->assertNotNull($failover);
        $this->assertSame($tokenB->id, $failover->id);
        $pool->release($failover, true);
    }

    public function test_syncs_static_env_session_keys_without_duplicating_token_hash(): void
    {
        config()->set('claude-mirror.pool.static_session_keys', [
            'sk-ant-sid01-env-static-1',
            'sk-ant-sid01-env-static-1',
        ]);

        $pool = $this->app->make(ClaudeTokenPoolManager::class);
        $token = $pool->acquire();

        $this->assertNotNull($token);
        $this->assertSame(1, ClaudeMirrorToken::count());
        $this->assertSame('sk-ant-sid01-env-static-1', $token->session_key);
        $pool->release($token, true);
    }
}
