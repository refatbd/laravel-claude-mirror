<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class AdminControllerTest extends TestCase
{
    public function test_health_endpoint_returns_runtime_status_and_pool_metrics(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-health-1',
            'org_id' => 'org-h1',
            'status' => 'active',
        ]);

        $res = $this->getJson('/claude-mirror/health');

        $res->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'transport_driver' => 'guzzle',
                'artifacts_mode' => 'subpath',
                'tokens' => [
                    'total' => 1,
                    'active' => 1,
                ],
            ]);
    }

    public function test_admin_portal_respects_local_open_production_fail_closed_and_admin_key_login(): void
    {
        // Local/testing open
        $this->get('/claude-mirror/admin')
            ->assertStatus(200)
            ->assertSee('Claude Mirror Control Panel');

        // Production fails closed when unset
        try {
            $this->app->detectEnvironment(static fn (): string => 'production');
            $this->get('/claude-mirror/admin')->assertStatus(403);
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }

        // Configured admin key login flow
        config()->set('claude-mirror.admin.key', 'secret-panel-key');

        $this->get('/claude-mirror/admin')->assertRedirect('/claude-mirror/admin/login');
        $this->get('/claude-mirror/admin/login')->assertStatus(200)->assertSee('Admin Key');

        $this->post('/claude-mirror/admin/login', ['admin_key' => 'wrong-key'])
            ->assertStatus(403);

        $loginRes = $this->post('/claude-mirror/admin/login', ['admin_key' => 'secret-panel-key']);
        $loginRes->assertRedirect('/claude-mirror/admin');
        $adminCookie = collect($loginRes->headers->getCookies())
            ->first(static fn ($c): bool => $c->getName() === SecurityService::ADMIN_COOKIE);
        $this->assertNotNull($adminCookie);

        $this->withUnencryptedCookie(SecurityService::ADMIN_COOKIE, (string) $adminCookie->getValue())
            ->get('/claude-mirror/admin')
            ->assertStatus(200)
            ->assertSee('Claude Mirror Control Panel');

        $this->post('/claude-mirror/admin/logout')->assertRedirect('/claude-mirror/admin/login');
    }

    public function test_admin_can_add_verify_switch_org_test_and_delete_token(): void
    {
        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                    ['uuid' => 'org-console', 'name' => 'Console', 'capabilities' => ['api']],
                    ['uuid' => 'org-pro', 'name' => 'Tool Pro', 'capabilities' => ['chat', 'claude_pro']],
                ], JSON_THROW_ON_ERROR));
            }
        });

        $create = $this->post('/claude-mirror/admin/tokens', [
            'name' => 'My Claude Sub',
            'session_input' => 'Cookie: sessionKey=sk-ant-sid01-admin-create; cf_clearance=cf-clear-1',
        ]);
        $create->assertRedirect('/claude-mirror/admin');

        $token = ClaudeMirrorToken::first();
        $this->assertNotNull($token);
        $this->assertSame('org-pro', $token->org_id);
        $this->assertSame('pro', $token->plan_type);
        $this->assertSame('cf-clear-1', $token->cf_clearance);
        $this->assertCount(2, $token->account_meta['organizations'] ?? []);

        // Switch org rejects malformed cookie-injection input
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/org', ['org_id' => 'org-bad; sessionKey=evil'])
            ->assertRedirect('/claude-mirror/admin');
        $this->assertSame('org-pro', $token->fresh()->org_id);

        // Switch org valid
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/org', ['org_id' => 'org-console'])
            ->assertRedirect('/claude-mirror/admin');
        $this->assertSame('org-console', $token->fresh()->org_id);

        // Live probe test
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/test')
            ->assertRedirect('/claude-mirror/admin');
        $this->assertSame('active', $token->fresh()->status);

        // Delete token
        $this->delete('/claude-mirror/admin/tokens/' . $token->id)
            ->assertRedirect('/claude-mirror/admin');
        $this->assertSame(0, ClaudeMirrorToken::count());
    }

    public function test_admin_can_save_runtime_settings_and_clear_failures(): void
    {
        $this->app->make(FailureTracker::class)->record('upstream_http_403', 'r1', 'upstream_cf_or_auth_blocked', 'blocked');
        $this->assertCount(1, $this->app->make(FailureTracker::class)->recent());

        $this->post('/claude-mirror/admin/settings', [
            'transport_driver' => 'sidecar',
            'sidecar_url' => 'http://127.0.0.1:9898',
            'http_proxy' => 'socks5://127.0.0.1:1080',
            'artifacts_mode' => 'subdomain',
            'usercontent_domain' => 'uc.example.com',
            'frame_domain' => 'frame.example.com',
            'allowed_hosts' => 'claude.example.com, uc.example.com',
        ])->assertRedirect('/claude-mirror/admin');

        $this->assertSame('sidecar', config('claude-mirror.transport.driver'));
        $this->assertSame('subdomain', config('claude-mirror.artifacts.mode'));

        $this->post('/claude-mirror/admin/failures/clear')->assertRedirect('/claude-mirror/admin');
        $this->assertCount(0, $this->app->make(FailureTracker::class)->recent());
    }
}
