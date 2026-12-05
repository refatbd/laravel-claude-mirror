<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Http\UploadedFile;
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

    public function test_admin_panel_exposes_accessible_labels_token_diagnostics_and_pool_telemetry_settings(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Problem Account',
            'session_key' => 'sk-ant-sid01-diag-account',
            'org_id' => 'org-diag',
            'status' => 'cooldown',
            'consecutive_errors' => 2,
            'cooldown_until' => now()->addSeconds(45),
            'last_error' => 'Rate limit hit (HTTP 429)',
        ]);

        $this->app->make(FailureTracker::class)->record('upstream_http_502', 'req-502', 'upstream_http_502', 'Empty HTTP 502 response');

        $html = (string) $this->get('/claude-mirror/admin')->assertStatus(200)->getContent();

        // Explicit label->id associations and autocomplete on sensitive/credential inputs
        $this->assertStringContainsString('<label for="tok_name">', $html);
        $this->assertStringContainsString('id="tok_name"', $html);
        $this->assertStringContainsString('<label for="tok_session_input">', $html);
        $this->assertStringContainsString('id="tok_session_input"', $html);
        $this->assertStringContainsString('autocomplete="off"', $html);
        $this->assertStringContainsString('<label for="set_transport_driver">', $html);
        $this->assertStringContainsString('for="set_block_telemetry"', $html);
        $this->assertStringContainsString('id="set_block_telemetry"', $html);
        $this->assertStringContainsString('<label for="set_cooldown_seconds">', $html);
        $this->assertStringContainsString('<label for="set_max_concurrent">', $html);
        $this->assertStringContainsString('class="nowrap"', $html);

        // Token error/cooldown diagnostic visibility
        $this->assertStringContainsString('2 errors', $html);
        $this->assertStringContainsString('Rate limit hit (HTTP 429)', $html);

        // Saving pool/telemetry runtime settings with input clamping and explicit toggle
        $this->post('/claude-mirror/admin/settings', [
            'block_telemetry' => '0',
            'cooldown_seconds' => '-10',
            'max_concurrent_per_token' => '0',
        ])->assertRedirect('/claude-mirror/admin');

        $this->assertFalse(config('claude-mirror.browser.block_telemetry'));
        $this->assertSame(5, config('claude-mirror.pool.cooldown_seconds'));
        $this->assertSame(1, config('claude-mirror.pool.max_concurrent_per_token'));

        $this->post('/claude-mirror/admin/settings', [
            'block_telemetry' => '1',
            'cooldown_seconds' => '120',
            'max_concurrent_per_token' => '8',
        ])->assertRedirect('/claude-mirror/admin');

        $this->assertTrue(config('claude-mirror.browser.block_telemetry'));
        $this->assertSame(120, config('claude-mirror.pool.cooldown_seconds'));
        $this->assertSame(8, config('claude-mirror.pool.max_concurrent_per_token'));

        // Login form autocomplete hygiene
        config()->set('claude-mirror.admin.key', 'secret-panel-key');
        $loginHtml = (string) $this->get('/claude-mirror/admin/login')->assertStatus(200)->getContent();
        $this->assertStringContainsString('autocomplete="current-password"', $loginHtml);
    }

    public function test_admin_auto_configures_from_uploaded_file_or_pasted_export_with_name_org_and_user_agent(): void
    {
        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                    ['uuid' => 'org-console', 'name' => 'Console Free', 'capabilities' => ['chat']],
                    ['uuid' => 'org-pro', 'name' => 'Tool Pro', 'capabilities' => ['chat', 'claude_pro']],
                ], JSON_THROW_ON_ERROR));
            }
        });

        $adminHtml = (string) $this->get('/claude-mirror/admin')->assertStatus(200)->getContent();
        $this->assertStringContainsString('enctype="multipart/form-data"', $adminHtml);
        $this->assertStringContainsString('id="tok_session_file"', $adminHtml);
        $this->assertStringContainsString('id="tok_dropzone"', $adminHtml);
        $this->assertStringContainsString('id="tok_auto_submit"', $adminHtml);

        $jwtPayload = rtrim(strtr(base64_encode('{"name":"Refat Export"}'), '+/', '-_'), '=');
        $fileContent = "\xEF\xBB\xBF" . json_encode([
            ['name' => 'routingHint', 'value' => 'sk-ant-rh-hdr.' . $jwtPayload . '.sig'],
            ['name' => 'lastActiveOrg', 'value' => 'org-console'],
            ['name' => 'sessionKey', 'value' => 'sk-ant-sid02-uploaded-file-token'],
        ], JSON_THROW_ON_ERROR);

        $file = UploadedFile::fake()->createWithContent('calude.txt', $fileContent);
        $this->post('/claude-mirror/admin/tokens', [
            'session_file' => $file,
        ])->assertRedirect('/claude-mirror/admin');

        $token = ClaudeMirrorToken::first();
        $this->assertNotNull($token);
        $this->assertSame('Refat Export', $token->name);
        $this->assertSame('org-console', $token->org_id);
        $this->assertSame('free', $token->plan_type);
        $this->assertSame('active', $token->status);

        // Pasting cURL/headers with User-Agent auto-configures user_agent too
        $this->post('/claude-mirror/admin/tokens', [
            'session_input' => "curl 'https://claude.ai/api/organizations' -H 'user-agent: Mozilla/5.0 PastedUA/1.0' -H 'cookie: sessionKey=sk-ant-sid02-curl-paste; cf_clearance=cf-curl-1; lastActiveOrg=org-pro'",
        ])->assertRedirect('/claude-mirror/admin');

        $curlToken = ClaudeMirrorToken::orderByDesc('id')->first();
        $this->assertNotNull($curlToken);
        $this->assertSame('Mozilla/5.0 PastedUA/1.0', $curlToken->user_agent);
        $this->assertSame('cf-curl-1', $curlToken->cf_clearance);
        $this->assertSame('org-pro', $curlToken->org_id);
        $this->assertSame('pro', $curlToken->plan_type);
    }

    public function test_admin_can_edit_token_user_agent_cf_clearance_and_proxy_without_secret_leaks(): void
    {
        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                    ['uuid' => 'org-edit-1', 'name' => 'Edited Org', 'capabilities' => ['chat', 'claude_pro']],
                ], JSON_THROW_ON_ERROR));
            }
        });

        $token = ClaudeMirrorToken::create([
            'name' => 'Editable Account',
            'session_key' => 'sk-ant-sid01-edit-secret-999',
            'org_id' => 'org-edit-1',
            'status' => 'active',
        ]);

        // Pre-render checks labels & empty secret defaults
        $html = (string) $this->get('/claude-mirror/admin')->assertStatus(200)->getContent();
        $this->assertStringContainsString('id="tok_edit_row_' . $token->id . '"', $html);
        $this->assertStringContainsString('<label for="tok_edit_ua_' . $token->id . '">', $html);
        $this->assertStringContainsString('<label for="tok_edit_cf_' . $token->id . '">', $html);
        $this->assertStringContainsString('Use Current Browser UA', $html);
        $this->assertStringContainsString('cf_clearance: None', $html);
        $this->assertStringContainsString('UA: Default', $html);
        $this->assertStringNotContainsString('sk-ant-sid01-edit-secret-999', $html);

        // Update label, UA, cf_clearance (with prefix/injection cleanup), proxy, and verify
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/update', [
            'name' => 'Updated Label',
            'user_agent' => "Mozilla/5.0 Chrome/133\r\nInjected: 1",
            'cf_clearance' => 'cf_clearance=cf-secret-xyz; evil=1',
            'proxy_url' => 'socks5://user:pass@127.0.0.1:1080',
            'verify_after_save' => '1',
        ])->assertRedirect('/claude-mirror/admin');

        $fresh = $token->fresh();
        $this->assertSame('Updated Label', $fresh->name);
        $this->assertSame('Mozilla/5.0 Chrome/133Injected: 1', $fresh->user_agent);
        $this->assertSame('cf-secret-xyz', $fresh->cf_clearance);
        $this->assertSame('socks5://user:pass@127.0.0.1:1080', $fresh->proxy_url);
        $this->assertSame('pro', $fresh->plan_type);

        // Leaving secret inputs blank preserves stored cf_clearance and proxy_url; raw secrets never leak to HTML
        $afterHtml = (string) $this->get('/claude-mirror/admin')->assertStatus(200)->getContent();
        $this->assertStringContainsString('cf_clearance: Set', $afterHtml);
        $this->assertStringContainsString('UA: Custom', $afterHtml);
        $this->assertStringContainsString('Proxy: Custom', $afterHtml);
        $this->assertStringNotContainsString('cf-secret-xyz', $afterHtml);
        $this->assertStringNotContainsString('user:pass@127.0.0.1:1080', $afterHtml);

        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/update', [
            'name' => 'Kept Secrets',
            'user_agent' => 'Mozilla/5.0 Chrome/134',
            'cf_clearance' => '',
            'proxy_url' => '',
        ])->assertRedirect('/claude-mirror/admin');

        $fresh2 = $token->fresh();
        $this->assertSame('Kept Secrets', $fresh2->name);
        $this->assertSame('Mozilla/5.0 Chrome/134', $fresh2->user_agent);
        $this->assertSame('cf-secret-xyz', $fresh2->cf_clearance);
        $this->assertSame('socks5://user:pass@127.0.0.1:1080', $fresh2->proxy_url);

        // Reject invalid proxy URL scheme without modifying fields
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/update', [
            'name' => 'Should Not Save',
            'proxy_url' => 'javascript://bad-proxy',
        ])->assertRedirect('/claude-mirror/admin');
        $this->assertSame('Kept Secrets', $token->fresh()->name);

        // Explicit clear checkboxes remove stored secrets & UA override
        $this->post('/claude-mirror/admin/tokens/' . $token->id . '/update', [
            'user_agent' => '',
            'clear_cf_clearance' => '1',
            'clear_proxy_url' => '1',
        ])->assertRedirect('/claude-mirror/admin');

        $cleared = $token->fresh();
        $this->assertNull($cleared->user_agent);
        $this->assertNull($cleared->cf_clearance);
        $this->assertNull($cleared->proxy_url);
    }
}
