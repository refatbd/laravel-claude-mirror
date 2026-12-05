<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

class SaaSHooksTest extends TestCase
{
    public function test_all_claude_mirror_saas_hooks_and_base_path_delegation(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-saas-hook',
            'org_id' => 'org-saas',
            'status' => 'active',
        ]);

        $released = false;
        $streamEvents = [];

        ClaudeMirror::shouldProxyRequestUsing(static fn (Request $req): bool => !str_starts_with(trim($req->path(), '/'), 'dashboard'));
        ClaudeMirror::resolveWebContextUsing(static function () use ($token, &$released): array {
            return [
                'token' => $token,
                'base_path' => '/w/claude',
                'session_user' => ['email' => 'saas-user@example.com'],
                'release' => static function () use (&$released): void {
                    $released = true;
                },
            ];
        });
        ClaudeMirror::customizeBrowserSessionUsing(static function (array $payload): array {
            $payload['account']['email_address'] = 'masked@example.com';
            return $payload;
        });
        ClaudeMirror::interceptBackendRequestUsing(static function (Request $req, string $path): ?Response {
            if (str_contains($path, 'blocked-by-quota')) {
                return response()->json(['error' => 'quota_exceeded'], 429);
            }
            return null;
        });
        ClaudeMirror::observeBackendStreamUsing(static function (string $event, array $telemetry) use (&$streamEvents): void {
            $streamEvents[] = ['event' => $event, 'telemetry' => $telemetry];
        });
        ClaudeMirror::filterBackendResponseUsing(static function (Response $res): Response {
            $res->headers->set('X-SaaS-Filtered', '1');
            return $res;
        });
        ClaudeMirror::injectBrowserHtmlUsing(static fn (string $html): string => str_replace('</body>', '<div id="saas-widget"></div></body>', $html));
        ClaudeMirror::filterBrowserResponseHeadersUsing(static function (array $headers): array {
            $headers['X-Robots-Tag'] = 'noindex';
            return $headers;
        });

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                if (str_contains($url, '/edge-api/bootstrap')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"account":{"email_address":"real-owner@gmail.com"}}');
                }
                if (str_contains($url, '/completion')) {
                    return new TransportResponse(
                        200,
                        ['Content-Type' => ['text/event-stream']],
                        "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-sonnet-4-5\"}}\n\nevent: message_delta\ndata: {\"type\":\"message_delta\",\"usage\":{\"output_tokens\":25}}\n\nevent: message_stop\ndata: {\"type\":\"message_stop\"}\n\n"
                    );
                }
                return new TransportResponse(200, ['Content-Type' => ['text/html']], '<html><head></head><body><a href="https://claude.ai/new">New</a></body></html>');
            }
        });

        // Excluded by guard
        $this->get('/dashboard')->assertStatus(404);

        // HTML injection & header filter & base_path
        $page = $this->get('/new');
        $page->assertStatus(200);
        $this->assertSame('noindex', $page->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('<div id="saas-widget"></div>', (string) $page->getContent());
        $this->assertStringContainsString('/w/claude/new', (string) $page->getContent());
        $this->assertTrue($released);

        // Bootstrap customizer & filterBackendResponseUsing
        $boot = $this->get('/edge-api/bootstrap');
        $boot->assertStatus(200)->assertJson(['account' => ['email_address' => 'masked@example.com']]);
        $this->assertSame('1', $boot->headers->get('X-SaaS-Filtered'));

        // Interceptor short-circuit
        $this->get('/api/blocked-by-quota')->assertStatus(429)->assertJson(['error' => 'quota_exceeded']);

        // Stream observer
        $sse = $this->postJson('/api/organizations/org-saas/chat_conversations/conv-77/completion', ['prompt' => 'Test']);
        $sse->assertStatus(200);
        $sse->streamedContent();
        $this->assertNotEmpty($streamEvents);
        $events = array_column($streamEvents, 'event');
        $this->assertContains('delta', $events);
        $last = end($streamEvents);
        $this->assertSame('completed', $last['event']);
        $this->assertSame('claude-sonnet-4-5', $last['telemetry']['model']);
        $this->assertSame(25, $last['telemetry']['output_tokens']);
    }

    public function test_post_api_routes_skip_laravel_13_prevent_request_forgery_when_web_middleware_attached(): void
    {
        config()->set('claude-mirror.routes.api_middleware', ['web']);
        $this->reloadRoutesWithCurrentConfig();

        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-csrf-test',
            'org_id' => 'org-csrf',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"ok":true}');
            }
        });

        $this->postJson('/api/organizations/org-csrf/chat_conversations', ['name' => 'NoCSRF'])
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
    }

    public function test_configurable_saas_identifiers_and_artifact_origin_metadata(): void
    {
        config([
            'claude-mirror.saas.internal_prefix' => '/_uniai',
            'claude-mirror.saas.blocked_client_cookies' => ['uniai_proxy_session', 'uniai_device_uuid'],
            'claude-mirror.saas.pool_status_header' => 'X-UniAI-Pool-Status',
            'claude-mirror.saas.pool_busy_code' => 'uniai_pool_busy',
        ]);

        // 1. ClaudeBrowserPatchManager preserves /_uniai/* in subpath mode without prefixing /w/claude
        $patcher = app(\Refatbd\LaravelClaudeMirror\Services\ClaudeBrowserPatchManager::class);
        $patched = $patcher->patchHtml('<html><head></head><body></body></html>', 'http://localhost', '/w/claude');
        $this->assertStringContainsString('/_uniai/', $patched);

        // 2. ResolvesClaudeProxyContext strips configured blocked cookies
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-saas-clean',
            'org_id' => 'org-saas',
            'status' => 'active',
        ]);
        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $options;
                return new TransportResponse(200, ['Content-Type' => ['text/html']], '<html><head></head><body>Artifact</body></html>');
            }
        });

        $capturedIsArtifact = [];
        ClaudeMirror::resolveWebContextUsing(function (Request $req) use ($token, &$capturedIsArtifact): array {
            $capturedIsArtifact['resolver_attr'] = (bool) $req->attributes->get('claude_is_artifact_origin', false);
            return ['token' => $token, 'skip_token_pool' => $capturedIsArtifact['resolver_attr']];
        });
        ClaudeMirror::injectBrowserHtmlUsing(function (string $html, Request $req, array $ctx) use (&$capturedIsArtifact): string {
            $capturedIsArtifact['injector_meta'] = (bool) ($ctx['meta']['is_artifact_origin'] ?? false);
            return $html;
        });

        $this->withUnencryptedCookies([
            'uniai_proxy_session' => 'must-not-leak',
            'uniai_device_uuid' => 'must-not-leak-dev',
            'ion-vk' => 'safe-vk',
        ])->get('/new')->assertOk();

        $sentCookie = (string) ($captured[0]['headers']['Cookie'] ?? '');
        $this->assertStringNotContainsString('uniai_proxy_session', $sentCookie);
        $this->assertStringNotContainsString('uniai_device_uuid', $sentCookie);
        $this->assertStringContainsString('ion-vk=safe-vk', $sentCookie);
        $this->assertFalse($capturedIsArtifact['resolver_attr']);
        $this->assertFalse($capturedIsArtifact['injector_meta']);

        // 3. Artifact origin propagates is_artifact_origin flag to resolver & HTML injector
        $this->get('/__claude_usercontent/frame.html')->assertOk();
        $this->assertTrue($capturedIsArtifact['resolver_attr']);
        $this->assertTrue($capturedIsArtifact['injector_meta']);

        // 4. Busy pool emits configured header & code on both API & browser proxies
        ClaudeMirror::resolveWebContextUsing(fn () => ['meta' => ['pool_status' => 'busy']]);
        $this->getJson('/api/organizations/org-saas/chat_conversations')
            ->assertStatus(503)
            ->assertHeader('X-UniAI-Pool-Status', 'busy')
            ->assertJsonPath('code', 'uniai_pool_busy');
    }

    private function reloadRoutesWithCurrentConfig(): void
    {
        require __DIR__ . '/../../routes/web.php';
        app('router')->getRoutes()->refreshNameLookups();
    }
}
