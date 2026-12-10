<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeClientTest extends TestCase
{
    public function test_organization_verification_uses_a_server_side_json_request(): void
    {
        $transport = new class implements ClaudeTransportInterface {
            public array $request = [];

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->request = [$method, $url, $options['headers']];

                return new TransportResponse(200, [], '[{"uuid":"org-test"}]');
            }
        };
        $client = new ClaudeClient($transport);

        $this->assertSame([['uuid' => 'org-test']], $client->fetchOrganizations('sk-ant-sid01-test', null, 'TestClient'));
        $this->assertSame(['GET', 'https://claude.ai/api/organizations', [
            'Accept' => 'application/json',
            'Cookie' => 'sessionKey=sk-ant-sid01-test',
            'User-Agent' => 'TestClient',
        ]], $transport->request);
    }

    public function test_detects_the_cloudflare_challenge_header_without_html_markers(): void
    {
        $transport = new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(403, ['Cf-Mitigated' => ['challenge']], 'Opaque response');
            }
        };

        $this->expectException(UpstreamRequestException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('Cloudflare returned a browser challenge.');

        (new ClaudeClient($transport))->fetchOrganizations('test-session');
    }

    public function test_derives_deterministic_non_secret_client_session_marker_and_device_id(): void
    {
        $security = $this->app->make(SecurityService::class);

        $token = ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-super-secret-value-1234',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $markerA = $security->deriveClientSessionMarker($token);
        $markerB = $security->deriveClientSessionMarker($token->fresh());

        $this->assertSame($markerA, $markerB);
        $this->assertMatchesRegularExpression('/^[\w-]+$/', $markerA);
        $this->assertNotSame('1', $markerA);
        $this->assertNotSame('""', $markerA);
        $this->assertStringNotContainsString('sk-ant-sid01', $markerA);
        $this->assertStringNotContainsString('super-secret', $markerA);

        $deviceA = $security->deriveClientDeviceId($token);
        $deviceB = $security->deriveClientDeviceId($token->fresh());

        $this->assertSame($deviceA, $deviceB);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $deviceA
        );

        $otherToken = ClaudeMirrorToken::create([
            'name' => 'Secondary',
            'session_key' => 'sk-ant-sid01-another-secret-value-9999',
            'org_id' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4',
            'status' => 'active',
        ]);

        $this->assertNotSame($markerA, $security->deriveClientSessionMarker($otherToken));
        $this->assertNotSame($deviceA, $security->deriveClientDeviceId($otherToken));
    }

    public function test_builds_upstream_cookie_header_with_sanitized_extra_cookies_without_overriding_auth(): void
    {
        $transport = new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, [], '[]');
            }
        };

        $client = new ClaudeClient($transport);
        $token = ClaudeMirrorToken::create([
            'name' => 'Primary',
            'session_key' => 'sk-ant-sid01-real-secret',
            'cf_clearance' => 'cf-clear-abc',
            'org_id' => 'org-real-1234',
            'status' => 'active',
        ]);

        $defaultHeader = $client->buildUpstreamCookieHeader($token);
        $this->assertSame('sessionKey=sk-ant-sid01-real-secret; lastActiveOrg=org-real-1234; cf_clearance=cf-clear-abc', $defaultHeader);

        $withExtras = $client->buildUpstreamCookieHeader($token, null, [
            'sessionKey' => 'spoofed-key',
            'lastActiveOrg' => 'spoofed-org',
            'cf_clearance' => 'spoofed-cf',
            'claude_mirror_affinity' => '1.sig',
            'sessionKeyLC' => "cm_valid123;\r\nevil=1",
            'sessionKeyV3LC' => 'cm_valid123',
            '__Host-chat-host' => 'classic',
        ]);

        $this->assertStringContainsString('sessionKey=sk-ant-sid01-real-secret', $withExtras);
        $this->assertStringContainsString('lastActiveOrg=org-real-1234', $withExtras);
        $this->assertStringContainsString('cf_clearance=cf-clear-abc', $withExtras);
        $this->assertStringContainsString('sessionKeyLC=cm_valid123evil=1', $withExtras);
        $this->assertStringNotContainsString('; evil=1', $withExtras);
        $this->assertStringContainsString('sessionKeyV3LC=cm_valid123', $withExtras);
        $this->assertStringContainsString('__Host-chat-host=classic', $withExtras);
        $this->assertStringNotContainsString('spoofed', $withExtras);
        $this->assertStringNotContainsString('claude_mirror_affinity', $withExtras);
    }

    public function test_captures_edge_cookies_and_preserves_explicit_credentials(): void
    {
        $calls = 0;
        $transport = new class ($calls) implements ClaudeTransportInterface {
            public function __construct(private int &$calls) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return new TransportResponse(
                        200,
                        [
                            'Set-Cookie' => [
                                '__cf_bm=edge_bm_token_123; Path=/; HttpOnly',
                                '_cfuvid=cfuvid_val_456; Path=/',
                                'sessionKey=evil-hijack-key; Path=/',
                                'evil_tracker=ignoreme; Path=/',
                            ],
                        ],
                        '[{"uuid":"org-1111","name":"Personal","capabilities":["chat"]}]'
                    );
                }

                return new TransportResponse(200, [], '[]');
            }
        };

        $client = new ClaudeClient($transport);
        $orgs = $client->fetchOrganizations('sk-ant-sid01-edge-test');
        $this->assertCount(1, $orgs);

        $tokenWithoutClearance = ClaudeMirrorToken::create([
            'name' => 'No Clearance',
            'session_key' => 'sk-ant-sid01-edge-test',
            'org_id' => 'org-1111',
            'status' => 'active',
        ]);

        // Captured during fetchOrganizations via sessionKey cache key
        $headerAfterOrg = $client->buildUpstreamCookieHeader($tokenWithoutClearance);
        $this->assertStringContainsString('sessionKey=sk-ant-sid01-edge-test', $headerAfterOrg);
        $this->assertStringContainsString('__cf_bm=edge_bm_token_123', $headerAfterOrg);
        $this->assertStringContainsString('_cfuvid=cfuvid_val_456', $headerAfterOrg);
        $this->assertStringNotContainsString('evil-hijack-key', $headerAfterOrg);
        $this->assertStringNotContainsString('evil_tracker', $headerAfterOrg);

        // Capture cf_clearance from upstream response when token has none
        $client->captureEdgeCookiesFromHeaders($tokenWithoutClearance, [
            'Set-Cookie' => ['cf_clearance=cf_edge_issued_789; Path=/'],
        ]);
        $headerWithIssuedCf = $client->buildUpstreamCookieHeader($tokenWithoutClearance);
        $this->assertStringContainsString('cf_clearance=cf_edge_issued_789', $headerWithIssuedCf);

        // Explicit DB cf_clearance takes strict priority and is never overwritten by Set-Cookie
        $tokenWithClearance = ClaudeMirrorToken::create([
            'name' => 'Explicit Clearance',
            'session_key' => 'sk-ant-sid01-explicit-test',
            'cf_clearance' => 'cf-db-explicit-999',
            'org_id' => 'org-2222',
            'status' => 'active',
        ]);
        $client->captureEdgeCookiesFromHeaders($tokenWithClearance, [
            'Set-Cookie' => [
                'cf_clearance=cf-should-not-override',
                '__cf_bm=edge_bm_explicit_555',
            ],
        ]);
        $headerExplicit = $client->buildUpstreamCookieHeader($tokenWithClearance);
        $this->assertStringContainsString('cf_clearance=cf-db-explicit-999', $headerExplicit);
        $this->assertStringNotContainsString('cf-should-not-override', $headerExplicit);
        $this->assertStringContainsString('__cf_bm=edge_bm_explicit_555', $headerExplicit);
    }
}
