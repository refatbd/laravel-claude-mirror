<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeBrowserProxyTest extends TestCase
{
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

    public function test_rewrites_static_js_assets_with_no_store_cache_control(): void
    {
        $capturedUrls = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($capturedUrls) implements ClaudeTransportInterface {
            public function __construct(private array &$capturedUrls) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->capturedUrls[] = $url;
                if (str_ends_with($url, '.css')) {
                    return new TransportResponse(200, ['Content-Type' => ['text/css']], 'body{background:url("https://claude.ai/images/bg.png")}');
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['application/javascript']],
                    'export const api = "https://claude.ai/edge-api/bootstrap";'
                );
            }
        });

        $res = $this->get('/_next/static/chunks/main.js');
        $res->assertStatus(200);
        $this->assertSame('https://claude.ai/_next/static/chunks/main.js', $capturedUrls[0]);
        $this->assertStringContainsString('http://localhost/edge-api/bootstrap', (string) $res->getContent());
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));

        $css = $this->get('/assets/app.css');
        $css->assertStatus(200);
        $this->assertSame('https://claude.ai/assets/app.css', $capturedUrls[1]);
        $this->assertStringContainsString('http://localhost/images/bg.png', (string) $css->getContent());
    }
}
