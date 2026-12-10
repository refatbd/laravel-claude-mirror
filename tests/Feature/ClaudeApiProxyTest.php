<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeApiProxyTest extends TestCase
{
    public function test_proxies_edge_api_and_streams_sse_completion(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-sse-token',
            'org_id' => 'org-111',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
                if (str_contains($url, '/edge-api/bootstrap')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"account":{"uuid":"acc-1"}}');
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/event-stream; charset=utf-8']],
                    "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"model\":\"claude-opus-4-1\"}}\n\nevent: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Hi\"}}\n\nevent: message_stop\ndata: {\"type\":\"message_stop\"}\n\n"
                );
            }
        });

        $boot = $this->get('/edge-api/bootstrap');
        $boot->assertStatus(200)->assertJson(['account' => ['uuid' => 'acc-1']]);
        $this->assertSame('https://claude.ai/edge-api/bootstrap', $captured[0]['url']);

        $sse = $this->postJson('/api/organizations/org-111/chat_conversations/conv-99/completion', [
            'prompt' => 'Hello',
        ]);
        $sse->assertStatus(200);
        $this->assertSame('https://claude.ai/api/organizations/org-111/chat_conversations/conv-99/completion', $captured[1]['url']);
        $this->assertTrue($captured[1]['options']['stream']);
        $content = $sse->streamedContent();
        $this->assertStringContainsString('content_block_delta', $content);
        $this->assertStringContainsString('message_stop', $content);
    }

    public function test_routes_org_scoped_api_requests_to_owning_token(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Org 1',
            'session_key' => 'sk-ant-sid01-owner-one',
            'org_id' => 'org-111',
            'status' => 'active',
            'active_requests' => 0,
        ]);

        ClaudeMirrorToken::create([
            'name' => 'Org 2',
            'session_key' => 'sk-ant-sid01-owner-two',
            'org_id' => 'org-222',
            'status' => 'active',
            'active_requests' => 2,
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $options;
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '[]');
            }
        });

        $this->get('/api/organizations/org-222/chat_conversations')->assertStatus(200);
        $this->assertStringContainsString('sessionKey=sk-ant-sid01-owner-two', $captured[0]['headers']['Cookie']);
    }

    public function test_handles_cloudflare_challenge_gracefully_without_leaking_tokens(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-cf-secret-xyz',
            'org_id' => 'org-cf',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(
                    403,
                    ['Content-Type' => ['text/html']],
                    '<html><title>Just a moment...</title><body>sessionKey=sk-ant-sid01-cf-secret-xyz</body></html>'
                );
            }
        });

        $res = $this->get('/api/organizations');
        $res->assertStatus(403);
        $this->assertStringNotContainsString('sk-ant-sid01-cf-secret-xyz', (string) $res->getContent());
        $this->assertSame('cooldown', $token->fresh()->status);

        $failures = $this->app->make(FailureTracker::class)->recent();
        $this->assertNotEmpty($failures);
        $this->assertSame('upstream_cf_or_auth_blocked', $failures[0]['protocolCategory']);
        $this->assertStringNotContainsString('sk-ant-sid01-cf-secret-xyz', (string) ($failures[0]['summary'] ?? ''));
    }

    public function test_handles_302_login_redirect_with_cooldown_and_json_error(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-expired-302',
            'org_id' => 'org-302',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(
                    302,
                    ['Location' => ['https://claude.ai/login?returnTo=/new']],
                    ''
                );
            }
        });

        $res = $this->get('/api/organizations');
        $res->assertStatus(502)
            ->assertJson(['code' => 'upstream_cf_or_auth_blocked']);
        $this->assertSame('cooldown', $token->fresh()->status);
    }

    public function test_rebuilds_multipart_file_upload_when_raw_body_is_empty(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-upload-test',
            'org_id' => 'org-up',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $options;
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"file_uuid":"file-999"}');
            }
        });

        $file = UploadedFile::fake()->create('spec.pdf', 4, 'application/pdf');
        $res = $this->post('/api/organizations/org-up/upload', ['file' => $file]);

        $res->assertStatus(200)->assertJson(['file_uuid' => 'file-999']);
        $this->assertStringContainsString('multipart/form-data; boundary=', (string) ($captured[0]['headers']['Content-Type'] ?? ''));
        $this->assertStringContainsString('spec.pdf', (string) ($captured[0]['body'] ?? ''));
    }

    public function test_forwards_compressed_completion_with_its_content_encoding(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-compressed-fixture',
            'org_id' => 'org-up',
            'status' => 'active',
        ]);
        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured = $options;

                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{}');
            }
        });

        $compressed = gzencode('{"prompt":"Test"}');
        $this->call('POST', '/api/organizations/org-up/chat_conversations/qa/completion', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_CONTENT_ENCODING' => 'gzip',
        ], $compressed)->assertOk();

        $this->assertSame($compressed, $captured['body']);
        $this->assertSame('gzip', $captured['headers']['Content-Encoding']);
    }

    public function test_releases_the_account_slot_when_an_upstream_body_cannot_be_read(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-broken-body-fixture',
            'org_id' => 'org-up',
            'status' => 'active',
        ]);
        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], streamDriver: static function (): never {
                    throw new \RuntimeException('Upstream body closed unexpectedly.');
                });
            }
        });

        $this->get('/api/organizations/org-up/chat_conversations')->assertServerError();
        $this->assertSame(0, $token->fresh()->active_requests);
    }

    public function test_does_not_treat_reserved_organizations_subpath_like_discoverable_as_org_id(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Primary Org',
            'session_key' => 'sk-ant-sid01-primary-org',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['url' => $url, 'options' => $options];
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['application/json']],
                    '{"organizations":[],"can_create_personal":true}'
                );
            }
        });

        $res = $this->get('/api/organizations/discoverable');
        $res->assertStatus(200)
            ->assertJson(['organizations' => [], 'can_create_personal' => true]);
        $this->assertSame('https://claude.ai/api/organizations/discoverable', $captured[0]['url']);
    }

    public function test_preserves_304_not_modified_and_non_auth_302_redirects_and_routes_v1_and_rpc(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'Conditional & RPC',
            'session_key' => 'sk-ant-sid01-conditional-token',
            'org_id' => 'org-cond',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
                if (str_contains($url, 'wiggle/download-file')) {
                    return new TransportResponse(304, ['ETag' => ['"abc-123"']], '');
                }
                if (str_contains($url, 'files/file-signed/contents')) {
                    return new TransportResponse(302, ['Location' => ['https://claude.ai/api/organizations/org-cond/download/signed']], '');
                }
                if (str_contains($url, '/v1/code/sessions/s-1/file')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/octet-stream']], 'RAW_BIN');
                }
                if (str_contains($url, '/claudeai-rpc/')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"ok":true}');
                }
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{}');
            }
        });

        $notMod = $this->get('/api/organizations/org-cond/conversations/c-1/wiggle/download-file?path=logo.svg', [
            'If-None-Match' => '"abc-123"',
        ]);
        $notMod->assertStatus(304);
        $this->assertSame('active', $token->fresh()->status);

        $redirect = $this->get('/api/organizations/org-cond/files/file-signed/contents');
        $redirect->assertStatus(302);
        $this->assertSame('http://localhost/api/organizations/org-cond/download/signed', $redirect->headers->get('Location'));
        $this->assertSame('active', $token->fresh()->status);

        $v1 = $this->get('/v1/code/sessions/s-1/file');
        $v1->assertStatus(200);
        $this->assertSame('RAW_BIN', $v1->getContent());
        $this->assertSame('https://claude.ai/v1/code/sessions/s-1/file', $captured[2]['url']);

        $rpc = $this->postJson('/claudeai-rpc/anthropic.bard.api.v1alpha.ConversationService/Read', ['x' => 1]);
        $rpc->assertStatus(200)->assertJson(['ok' => true]);
        $this->assertSame('https://claude.ai/claudeai-rpc/anthropic.bard.api.v1alpha.ConversationService/Read', $captured[3]['url']);
    }

    public function test_routes_org_uuid_files_preview_to_matching_organization_token(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Org First',
            'session_key' => 'sk-ant-sid01-org-first',
            'org_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            'status' => 'active',
        ]);
        ClaudeMirrorToken::create([
            'name' => 'Org Second',
            'session_key' => 'sk-ant-sid01-org-second',
            'org_id' => '11111111-1111-4111-8111-111111111111',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['url' => $url, 'headers' => $options['headers'] ?? []];
                return new TransportResponse(200, ['Content-Type' => ['image/png']], 'PNG');
            }
        });

        $res = $this->get('/api/11111111-1111-4111-8111-111111111111/files/22222222-2222-4222-8222-222222222222/preview');
        $res->assertStatus(200);
        $this->assertStringContainsString('sessionKey=sk-ant-sid01-org-second', $captured[0]['headers']['Cookie']);
    }

    public function test_does_not_record_failure_or_increment_token_errors_on_normal_4xx_and_avoids_fake_redirect_to(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => '4xx Tolerant',
            'session_key' => 'sk-ant-sid01-4xx-clean',
            'org_id' => 'org-4xx',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                if (str_contains($url, 'frame/types')) {
                    return new TransportResponse(404, ['Content-Type' => ['application/json']], '{"type":"error","error":{"type":"not_found_error","message":"Not found"}}');
                }
                if (str_contains($url, 'missing-empty')) {
                    return new TransportResponse(404, ['Content-Type' => ['text/plain']], '');
                }
                if (str_contains($url, 'invalid-action')) {
                    return new TransportResponse(422, ['Content-Type' => ['application/json']], '{"error":"validation_failed"}');
                }
                return new TransportResponse(502, ['Content-Type' => ['text/plain']], '');
            }
        });

        $this->get('/api/frame/types')
            ->assertStatus(404)
            ->assertJson(['error' => ['type' => 'not_found_error']]);

        $empty404 = $this->get('/api/organizations/org-4xx/missing-empty');
        $empty404->assertStatus(404);
        $this->assertSame('', (string) $empty404->getContent());

        $this->postJson('/api/organizations/org-4xx/invalid-action', ['x' => 1])
            ->assertStatus(422);

        $fresh = $token->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame(0, (int) $fresh->consecutive_errors);
        $this->assertNull($fresh->last_error);
        $this->assertCount(0, $this->app->make(FailureTracker::class)->recent());

        // Real 5xx failure IS recorded, and empty body must never show "Redirect to "
        $this->get('/api/organizations/org-4xx/upstream-down')->assertStatus(502);
        $failures = $this->app->make(FailureTracker::class)->recent();
        $this->assertCount(1, $failures);
        $this->assertSame('upstream_http_502', $failures[0]['code']);
        $this->assertStringNotContainsString('Redirect to', (string) ($failures[0]['summary'] ?? ''));
    }

    public function test_short_circuits_configured_telemetry_paths_only_when_block_telemetry_is_enabled(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'Telemetry Clean',
            'session_key' => 'sk-ant-sid01-tel-clean',
            'org_id' => 'org-tel',
            'status' => 'active',
        ]);

        $calls = 0;
        $this->app->instance(ClaudeTransportInterface::class, new class($calls) implements ClaudeTransportInterface {
            public function __construct(private int &$calls) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->calls++;
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"forwarded":true}');
            }
        });

        config()->set('claude-mirror.browser.block_telemetry', true);
        $this->post('/api/v2/rum?ddsource=browser')->assertStatus(204);
        $this->post('/api/mojito/v1', ['ping' => 1])->assertStatus(204);
        $this->post('/api/event_logging/v2/batch', ['events' => []])->assertStatus(204);
        $this->assertSame(0, $calls);
        $this->assertSame(0, (int) $token->fresh()->total_requests);

        config()->set('claude-mirror.browser.block_telemetry', false);
        $this->post('/api/v2/rum?ddsource=browser')
            ->assertStatus(200)
            ->assertJson(['forwarded' => true]);
        $this->assertSame(1, $calls);
        $this->assertSame(1, (int) $token->fresh()->total_requests);
    }
}
