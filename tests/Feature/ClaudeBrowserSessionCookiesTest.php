<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeBrowserSessionCookiesTest extends TestCase
{
    public function test_browser_html_response_sets_non_httponly_client_session_marker_cookies_and_org(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-secret-browser-test-xyz',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, [
                    'Content-Type' => ['text/html; charset=utf-8'],
                ], '<html><head><title>Claude</title></head><body><main>OK</main></body></html>');
            }
        });

        $response = $this->get('/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $response->assertStatus(200);

        $cookiesByName = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookiesByName[$cookie->getName()] = $cookie;
        }

        $this->assertArrayHasKey(SecurityService::AFFINITY_COOKIE, $cookiesByName);
        $this->assertTrue($cookiesByName[SecurityService::AFFINITY_COOKIE]->isHttpOnly());

        $this->assertArrayHasKey('lastActiveOrg', $cookiesByName);
        $this->assertFalse($cookiesByName['lastActiveOrg']->isHttpOnly());
        $this->assertSame('653b7a3b-9585-4ea6-9080-b9c1dd11eaa4', $cookiesByName['lastActiveOrg']->getValue());
        $this->assertSame('/', $cookiesByName['lastActiveOrg']->getPath());

        $this->assertArrayHasKey('sessionKeyLC', $cookiesByName);
        $this->assertArrayHasKey('sessionKeyV3LC', $cookiesByName);
        $this->assertFalse($cookiesByName['sessionKeyLC']->isHttpOnly());
        $this->assertFalse($cookiesByName['sessionKeyV3LC']->isHttpOnly());

        $lc = (string) $cookiesByName['sessionKeyLC']->getValue();
        $v3 = (string) $cookiesByName['sessionKeyV3LC']->getValue();
        $this->assertSame($lc, $v3);
        $this->assertMatchesRegularExpression('/^[\w-]+$/', $lc);
        $this->assertNotSame('1', $lc);
        $this->assertStringNotContainsString('sk-ant-sid01', $lc);
        $this->assertStringNotContainsString('secret-browser-test', $lc);

        $this->assertArrayHasKey('anthropic-device-id', $cookiesByName);
        $this->assertFalse($cookiesByName['anthropic-device-id']->isHttpOnly());
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            (string) $cookiesByName['anthropic-device-id']->getValue()
        );

        // Second request for the same token must produce deterministic identical markers
        $second = $this->get('/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $second->assertStatus(200);
        $secondCookies = [];
        foreach ($second->headers->getCookies() as $cookie) {
            $secondCookies[$cookie->getName()] = $cookie;
        }
        $this->assertSame($lc, $secondCookies['sessionKeyLC']->getValue());
        $this->assertSame($token->org_id, $secondCookies['lastActiveOrg']->getValue());

        // Preserves valid existing client anthropic-device-id without churning it
        $existingDeviceId = '11111111-2222-4333-8444-555555555555';
        $third = $this->withUnencryptedCookie('anthropic-device-id', $existingDeviceId)
            ->get('/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $third->assertStatus(200);
        $thirdCookies = [];
        foreach ($third->headers->getCookies() as $cookie) {
            $thirdCookies[$cookie->getName()] = $cookie;
        }
        $this->assertArrayNotHasKey('anthropic-device-id', $thirdCookies);
    }

    public function test_static_assets_and_artifact_frames_do_not_receive_client_session_cookies(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-secret-browser-test-xyz',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                if (str_ends_with($url, '.js')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/javascript']], 'console.log(1);');
                }
                return new TransportResponse(200, ['Content-Type' => ['text/html; charset=utf-8']], '<html><body>Artifact</body></html>');
            }
        });

        $asset = $this->get('/_next/static/chunks/main.js');
        $asset->assertStatus(200);
        $assetCookieNames = array_map(fn ($c) => $c->getName(), $asset->headers->getCookies());
        $this->assertNotContains('lastActiveOrg', $assetCookieNames);
        $this->assertNotContains('sessionKeyLC', $assetCookieNames);

        $artifact = $this->get('/__claude_usercontent/frame.html');
        $artifact->assertStatus(200);
        $artifactCookieNames = array_map(fn ($c) => $c->getName(), $artifact->headers->getCookies());
        $this->assertNotContains('lastActiveOrg', $artifactCookieNames);
        $this->assertNotContains('sessionKeyLC', $artifactCookieNames);
    }

    public function test_saas_hook_mode_still_receives_client_session_cookies_without_affinity_cookie(): void
    {
        $hookToken = new ClaudeMirrorToken([
            'name' => 'HookToken',
            'session_key' => 'sk-ant-sid01-hook-secret-abc',
            'org_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'status' => 'active',
        ]);

        ClaudeMirror::resolveWebContextUsing(fn () => [
            'token' => $hookToken,
            'org_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['text/html; charset=utf-8']], '<html><body>OK</body></html>');
            }
        });

        $response = $this->get('/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $response->assertStatus(200);

        $cookiesByName = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookiesByName[$cookie->getName()] = $cookie;
        }

        $this->assertArrayNotHasKey(SecurityService::AFFINITY_COOKIE, $cookiesByName);
        $this->assertArrayHasKey('lastActiveOrg', $cookiesByName);
        $this->assertSame('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', $cookiesByName['lastActiveOrg']->getValue());
        $this->assertArrayHasKey('sessionKeyLC', $cookiesByName);
        $this->assertArrayHasKey('sessionKeyV3LC', $cookiesByName);
        $this->assertArrayHasKey('anthropic-device-id', $cookiesByName);
    }

    public function test_propagates_safe_upstream_shell_cookies_on_html_without_leaking_auth_or_cf_cookies(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-secret-browser-test-xyz',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, [
                    'Content-Type' => ['text/html; charset=utf-8'],
                    'Set-Cookie' => [
                        '__Host-start-file=shell.en-US; Path=/; Secure; HttpOnly; SameSite=Lax',
                        'ion-vk=vk-token-abc; Path=/; Domain=.claude.ai; Secure; SameSite=Lax',
                        'activitySessionId=499e4817-766d-4e06-a354-add1b690f5bc; Path=/; Secure',
                        'sessionKey=sk-ant-sid01-must-never-leak; Path=/; HttpOnly; Secure',
                        'routingHint=sk-ant-rh-must-never-leak; Domain=.claude.ai; HttpOnly; Secure',
                        '__cf_bm=cf-must-never-leak; Domain=.claude.ai; HttpOnly; Secure',
                    ],
                ], '<html><head></head><body>OK</body></html>');
            }
        });

        // Loopback 127.0.0.1 is treated as a trustworthy origin for __Host- cookies
        $loopback = $this->get('http://127.0.0.1:8000/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $loopback->assertStatus(200);

        $cookies = [];
        foreach ($loopback->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie;
        }

        $this->assertArrayHasKey('__Host-start-file', $cookies);
        $this->assertSame('shell.en-US', $cookies['__Host-start-file']->getValue());
        $this->assertTrue($cookies['__Host-start-file']->isSecure());
        $this->assertNull($cookies['__Host-start-file']->getDomain());

        $this->assertArrayHasKey('ion-vk', $cookies);
        $this->assertSame('vk-token-abc', $cookies['ion-vk']->getValue());
        $this->assertNull($cookies['ion-vk']->getDomain());

        $this->assertArrayHasKey('activitySessionId', $cookies);
        $this->assertSame('499e4817-766d-4e06-a354-add1b690f5bc', $cookies['activitySessionId']->getValue());

        $this->assertArrayNotHasKey('sessionKey', $cookies);
        $this->assertArrayNotHasKey('routingHint', $cookies);
        $this->assertArrayNotHasKey('__cf_bm', $cookies);

        // Non-HTTPS non-loopback plain HTTP must omit __Host- cookies so browsers do not choke
        $plainHttp = $this->get('http://mirror.local/chat/5625f2fd-1577-4105-b1c1-6d31ceec054e');
        $plainHttp->assertStatus(200);
        $plainCookies = [];
        foreach ($plainHttp->headers->getCookies() as $cookie) {
            $plainCookies[$cookie->getName()] = $cookie;
        }
        $this->assertArrayNotHasKey('__Host-start-file', $plainCookies);
        $this->assertArrayHasKey('ion-vk', $plainCookies);
        $this->assertArrayHasKey('lastActiveOrg', $plainCookies);
    }

    public function test_forwards_browser_edge_headers_and_shell_cookies_to_app_start_with_fallback(): void
    {
        ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-real-token-xyz',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['url' => $url, 'headers' => $options['headers'] ?? []];
                return new TransportResponse(200, ['Content-Type' => ['application/json']], '{"ok":true}');
            }
        });

        // Request carrying browser Sec-* / x-* headers and shell cookies
        $res1 = $this->withHeaders([
            'Sec-Ch-Ua' => '"Chromium";v="134"',
            'Sec-Ch-Ua-Platform' => '"Windows"',
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-origin',
            'x-app-locale' => 'en-US',
            'x-activity-session-id' => '499e4817-766d-4e06-a354-add1b690f5bc',
            'x-admin-key' => 'should-never-forward-upstream',
        ])->withUnencryptedCookies([
            '__Host-start-file' => 'shell.en-US',
            '__Host-chat-host' => 'classic',
            'ion-vk' => 'vk-token-abc',
            'sessionKey' => 'spoofed-client-key',
            'claude_mirror_affinity' => '1.local-sig',
            'laravel_session' => 'local-laravel-sess',
        ])->get('/edge-api/bootstrap/653b7a3b-9585-4ea6-9080-b9c1dd11eaa4/app_start?cache_bust=1');

        $res1->assertStatus(200);
        $hdrs1 = array_change_key_case($captured[0]['headers'], CASE_LOWER);
        $this->assertSame('"Chromium";v="134", "Not:A-Brand";v="24", "Google Chrome";v="134"', $hdrs1['sec-ch-ua'] ?? null);
        $this->assertSame('"Windows"', $hdrs1['sec-ch-ua-platform'] ?? null);
        $this->assertSame('same-origin', $hdrs1['sec-fetch-site'] ?? null);
        $this->assertSame('en-US', $hdrs1['x-app-locale'] ?? null);
        $this->assertSame('499e4817-766d-4e06-a354-add1b690f5bc', $hdrs1['x-activity-session-id'] ?? null);
        $this->assertArrayNotHasKey('x-admin-key', $hdrs1);

        $cookie1 = (string) ($hdrs1['cookie'] ?? '');
        $this->assertStringContainsString('sessionKey=sk-ant-sid01-real-token-xyz', $cookie1);
        $this->assertStringContainsString('__Host-start-file=shell.en-US', $cookie1);
        $this->assertStringContainsString('__Host-chat-host=classic', $cookie1);
        $this->assertStringContainsString('ion-vk=vk-token-abc', $cookie1);
        $this->assertStringNotContainsString('spoofed-client-key', $cookie1);
        $this->assertStringNotContainsString('claude_mirror_affinity', $cookie1);
        $this->assertStringNotContainsString('laravel_session', $cookie1);

        // Plain HTTP / missing __Host-start-file still provides shell.en-US fallback on /edge-api/bootstrap
        $res2 = $this->get('/edge-api/bootstrap/653b7a3b-9585-4ea6-9080-b9c1dd11eaa4/app_start');
        $res2->assertStatus(200);
        $hdrs2 = array_change_key_case($captured[1]['headers'], CASE_LOWER);
        $this->assertStringContainsString('__Host-start-file=shell.en-US', (string) ($hdrs2['cookie'] ?? ''));
    }
}
