<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeBrowserProxyTest extends TestCase
{
    public function test_voice_relay_releases_only_the_matching_session_to_an_authorized_proxy(): void
    {
        $key = str_repeat('relay-key-', 4);
        config(['claude-mirror.voice.relay_key' => $key]);
        $org = '00000000-0000-4000-8000-000000000001';
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-voice-fixture',
            'org_id' => $org,
            'status' => 'active',
        ]);
        $endpoint = '/__claude_voice_authorize';
        $headers = [
            'Origin' => 'http://localhost',
            'X-Claude-Voice-Key' => $key,
            'X-Claude-Voice-Path' => "/api/ws/voice/webrtc/organizations/{$org}/chat_conversations/{$org}",
        ];

        $this->get($endpoint, array_replace($headers, ['X-Claude-Voice-Key' => 'wrong']))
            ->assertNotFound()->assertHeaderMissing('X-Claude-Voice-Cookie');
        $this->get($endpoint, array_replace($headers, ['Origin' => 'https://other.example']))
            ->assertForbidden()->assertHeaderMissing('X-Claude-Voice-Cookie');
        $this->get($endpoint, array_replace($headers, ['X-Claude-Voice-Path' => '/api/organizations']))
            ->assertNotFound()->assertHeaderMissing('X-Claude-Voice-Cookie');
        $this->get($endpoint, $headers)->assertNoContent()
            ->assertHeader('X-Claude-Voice-Cookie', "sessionKey=sk-ant-sid01-voice-fixture; lastActiveOrg={$org}");
        $this->assertSame(0, $token->fresh()->active_requests);
    }

    public function test_browser_proxy_forwards_parsed_multipart_uploads(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-browser-upload-test',
            'org_id' => 'org-upload',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, ...$options];
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"uploaded":true}');
            }
        });

        $this->post('/project/example/attachments', [
            'file' => UploadedFile::fake()->createWithContent('sample.txt', 'Claude Mirror upload fixture'),
            'label' => 'Project attachment',
        ], ['Content-Type' => 'multipart/form-data; boundary=consumed-by-php'])
            ->assertOk()
            ->assertJsonPath('uploaded', true);

        $request = $captured[0];
        $this->assertSame('https://claude.ai/project/example/attachments', $request['url']);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $request['headers']['Content-Type']);
        $this->assertStringNotContainsString('consumed-by-php', $request['headers']['Content-Type']);
        $this->assertStringContainsString('name="file"; filename="sample.txt"', $request['body']);
        $this->assertStringContainsString('Claude Mirror upload fixture', $request['body']);
        $this->assertMatchesRegularExpression('/name="label"(?:\r\n[^\r\n]+)*\r\n\r\nProject attachment\r\n--/', $request['body']);
    }

    public function test_proxies_claude_web_routes_with_rewritten_urls_and_early_patch(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Pro Account',
            'session_key' => 'sk-ant-sid01-browser-secret',
            'org_id' => 'org-111',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
                return new TransportResponse(
                    200,
                    [
                        'Content-Type' => ['text/html; charset=utf-8'],
                        'Content-Security-Policy' => ["default-src 'self'"],
                        'Set-Cookie' => ['sessionKey=leaked-from-upstream; HttpOnly'],
                    ],
                    '<!doctype html><html><head><script src="https://claude.ai/_next/static/app.js"></script></head><body>Back at it</body></html>'
                );
            }
        });

        $res = $this->get('/chat/6b06cde0-bb88-83ee-8c5a-7b491d50aa62');

        $res->assertStatus(200);
        $this->assertSame('https://claude.ai/chat/6b06cde0-bb88-83ee-8c5a-7b491d50aa62', $captured[0]['url']);
        $body = (string) $res->getContent();
        $this->assertStringContainsString('<script data-claude-mirror-patch="early">', $body);
        $this->assertStringContainsString('http://localhost/_next/static/app.js', $body);
        $this->assertStringNotContainsString('https://claude.ai/_next/', $body);
        $this->assertStringNotContainsString('sk-ant-sid01-browser-secret', $body);
        $this->assertSame('clear', $res->headers->get('Alt-Svc'));
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertNull($res->headers->get('Content-Security-Policy'));
    }

    public function test_isolates_browser_and_upstream_cookies(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-isolated',
            'org_id' => 'org-iso',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $options;
                return new TransportResponse(
                    200,
                    [
                        'Content-Type' => ['text/html; charset=utf-8'],
                        'Set-Cookie' => ['sessionKey=sk-ant-sid01-should-never-reach-browser; Path=/'],
                    ],
                    '<html><head></head><body>Clean</body></html>'
                );
            }
        });

        $res = $this->withCookies([
            'laravel_session' => 'secret-laravel-session',
            'XSRF-TOKEN' => 'secret-xsrf',
            'claude_mirror_admin' => 'secret-admin-cookie',
        ])->get('/new');

        $res->assertStatus(200);
        $sentCookie = $captured[0]['headers']['Cookie'] ?? '';
        $this->assertStringContainsString('sessionKey=sk-ant-sid01-isolated', $sentCookie);
        $this->assertStringNotContainsString('laravel_session', $sentCookie);
        $this->assertStringNotContainsString('XSRF-TOKEN', $sentCookie);
        $this->assertStringNotContainsString('claude_mirror_admin', $sentCookie);

        foreach ($res->headers->getCookies() as $cookie) {
            $this->assertNotSame('sessionKey', $cookie->getName());
        }
    }

    public function test_rewrites_and_caches_static_assets_while_keeping_next_data_no_store(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-cdn-test',
            'org_id' => 'org-cdn',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['url' => $url, 'headers' => $options['headers'] ?? []];
                if (str_ends_with($url, '.css')) {
                    return new TransportResponse(200, ['Content-Type' => ['text/css'], 'Pragma' => ['no-cache']], 'body{background:url("https://claude.ai/images/bg.png")}');
                }
                if (str_ends_with($url, '.json')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"pageProps":{"url":"https://claude.ai/new"}}');
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['application/javascript']],
                    'export const api = "https://claude.ai/edge-api/bootstrap";'
                );
            }
        });

        // 1. Hashed /_next/static asset: rewritten, cached server-side, immutable browser cache
        $res1 = $this->get('/_next/static/chunks/main.js');
        $res1->assertStatus(200);
        $this->assertSame('https://claude.ai/_next/static/chunks/main.js', $captured[0]['url']);
        $this->assertStringContainsString('http://localhost/edge-api/bootstrap', (string) $res1->getContent());
        $this->assertStringContainsString('immutable', strtolower((string) $res1->headers->get('Cache-Control')));
        $this->assertStringNotContainsString('no-store', strtolower((string) $res1->headers->get('Cache-Control')));

        // Second request hits MirrorCache without invoking transport
        $res2 = $this->get('/_next/static/chunks/main.js');
        $res2->assertStatus(200);
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('http://localhost/edge-api/bootstrap', (string) $res2->getContent());

        // 2. /assets/*.css: cached with Pragma stripped
        $css = $this->get('/assets/app.css');
        $css->assertStatus(200);
        $this->assertSame('https://claude.ai/assets/app.css', $captured[1]['url']);
        $this->assertStringContainsString('http://localhost/images/bg.png', (string) $css->getContent());
        $this->assertNull($css->headers->get('Pragma'));
        $this->assertStringContainsString('public', strtolower((string) $css->headers->get('Cache-Control')));

        // 3. /__claude_assets_proxy/*: public CDN skips token pool lock & strips sessionKey cookies
        $cdn1 = $this->get('/__claude_assets_proxy/claude-ai/v2/assets/v1/shared-960.js');
        $cdn1->assertStatus(200);
        $cdn2 = $this->get('/__claude_assets_proxy/claude-ai/v2/assets/v1/shared-960.js');
        $cdn2->assertStatus(200);
        $this->assertCount(3, $captured);
        $this->assertArrayNotHasKey('Cookie', $captured[2]['headers']);
        $this->assertSame(0, (int) $token->fresh()->total_requests);

        // 4. /_next/data/*.json: dynamic per-session data stays no-store and uncached
        $data1 = $this->get('/_next/data/build-99/new.json');
        $data1->assertStatus(200);
        $this->assertStringContainsString('no-store', strtolower((string) $data1->headers->get('Cache-Control')));
        $data2 = $this->get('/_next/data/build-99/new.json');
        $data2->assertStatus(200);
        $this->assertCount(5, $captured);

        // 5. /favicon.ico: cached server-side & immutable in browser without touching token pool
        $beforeFavicon = (int) $token->fresh()->total_requests;
        $fav1 = $this->get('/favicon.ico');
        $fav1->assertStatus(200);
        $this->assertStringContainsString('immutable', strtolower((string) $fav1->headers->get('Cache-Control')));
        $this->assertSame('Host', $fav1->headers->get('Vary'));

        $fav2 = $this->get('/favicon.ico');
        $fav2->assertStatus(200);
        $this->assertCount(6, $captured);
        $this->assertSame($beforeFavicon, (int) $token->fresh()->total_requests);
    }
}
