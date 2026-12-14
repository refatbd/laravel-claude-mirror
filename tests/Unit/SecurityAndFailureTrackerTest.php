<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class SecurityAndFailureTrackerTest extends TestCase
{
    public function test_failure_tracker_redacts_session_keys_and_cf_clearance(): void
    {
        $tracker = new FailureTracker(new MirrorCache());
        $tracker->record(
            'upstream_http_403',
            'req-1',
            'upstream_cf_blocked',
            'Failed using sessionKey=sk-ant-sid01-TOPSECRET999 and cf_clearance=CFSECRET888 with Bearer token123'
        );

        $entries = $tracker->recent();
        $this->assertCount(1, $entries);
        $this->assertSame('upstream_http_403', $entries[0]['code']);
        $this->assertStringNotContainsString('TOPSECRET999', $entries[0]['summary']);
        $this->assertStringNotContainsString('CFSECRET888', $entries[0]['summary']);
        $this->assertStringNotContainsString('token123', $entries[0]['summary']);
    }

    public function test_security_service_admin_authorization_policies(): void
    {
        $security = new SecurityService();
        $req = Request::create('/claude-mirror/admin', 'GET');

        // Local/testing open when unset
        $this->assertTrue($security->authorizeAdmin($req));

        try {
            // Production fails closed when unset
            $this->app->detectEnvironment(static fn (): string => 'production');
            $this->assertFalse($security->authorizeAdmin($req));

            // Explicit unauthenticated opt-in opens production
            config()->set('claude-mirror.admin.allow_unauthenticated', true);
            $this->assertTrue($security->authorizeAdmin($req));
            config()->set('claude-mirror.admin.allow_unauthenticated', false);

            // Configured admin key checks Bearer / X-Admin-Key / signed cookie
            config()->set('claude-mirror.admin.key', 'super-admin-secret');
            $this->assertFalse($security->authorizeAdmin($req));

            $bearerReq = Request::create('/claude-mirror/admin', 'GET', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer super-admin-secret']);
            $this->assertTrue($security->authorizeAdmin($bearerReq));

            $headerReq = Request::create('/claude-mirror/admin', 'GET', [], [], [], ['HTTP_X_ADMIN_KEY' => 'super-admin-secret']);
            $this->assertTrue($security->authorizeAdmin($headerReq));

            // Hook overrides key policy
            ClaudeMirror::authorizeAdminUsing(static fn (Request $r): bool => $r->headers->get('X-Hook-Allow') === '1');
            $this->assertFalse($security->authorizeAdmin($bearerReq));
            $hookReq = Request::create('/claude-mirror/admin', 'GET', [], [], [], ['HTTP_X_HOOK_ALLOW' => '1']);
            $this->assertTrue($security->authorizeAdmin($hookReq));
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    public function test_affinity_cookie_signing_and_allowed_hosts(): void
    {
        $security = new SecurityService();

        $signed = $security->signAffinity(42);
        $this->assertSame(42, $security->verifyAffinity($signed));
        $this->assertNull($security->verifyAffinity($signed . 'tamper'));
        $this->assertNull($security->verifyAffinity('invalid'));

        config()->set('claude-mirror.allowed_hosts', []);
        $this->assertTrue($security->isAllowedHost('anything.example.com'));

        config()->set('claude-mirror.allowed_hosts', ['claude.example.com']);
        $this->assertTrue($security->isAllowedHost('claude.example.com'));
        $this->assertFalse($security->isAllowedHost('evil.example.com'));
    }

    public function test_allowed_host_accepts_loopback_and_app_url_without_listing_them(): void
    {
        $security = new SecurityService();

        config()->set('app.url', 'https://claude.example.com');
        config()->set('claude-mirror.allowed_hosts', ['tenant.example.com']);

        // A non-empty allowlist used to reject every one of these, which broke
        // local development and reverse proxies that forward Host: 127.0.0.1.
        $this->assertTrue($security->isAllowedHost('127.0.0.1'));
        $this->assertTrue($security->isAllowedHost('127.0.0.1:8000'));
        $this->assertTrue($security->isAllowedHost('localhost:8000'));
        $this->assertTrue($security->isAllowedHost('LOCALHOST'));

        // The application's own host is implied by APP_URL.
        $this->assertTrue($security->isAllowedHost('claude.example.com'));

        // The list itself keeps working, and nothing else gets in.
        $this->assertTrue($security->isAllowedHost('tenant.example.com'));
        $this->assertFalse($security->isAllowedHost('evil.example.com'));
    }

    public function test_allowed_host_understands_ipv6_literals(): void
    {
        $security = new SecurityService();

        config()->set('app.url', 'https://claude.example.com');
        config()->set('claude-mirror.allowed_hosts', ['claude.example.com']);

        // Splitting a Host header on its first colon reduced every IPv6 literal
        // to an empty string, so these all answered 421 Misdirected Request.
        $this->assertTrue($security->isAllowedHost('::1'));
        $this->assertTrue($security->isAllowedHost('[::1]'));
        $this->assertTrue($security->isAllowedHost('[::1]:8000'));

        $this->assertFalse($security->isAllowedHost('[2001:db8::1]:8000'));
        $this->assertFalse($security->isAllowedHost(''));
        $this->assertFalse($security->isAllowedHost(null));
    }

    public function test_allowed_host_matches_wildcard_entries(): void
    {
        $security = new SecurityService();

        config()->set('app.url', '');
        config()->set('claude-mirror.allowed_hosts', ['*.example.com']);

        $this->assertTrue($security->isAllowedHost('tenant.example.com'));
        $this->assertTrue($security->isAllowedHost('tenant.example.com:8443'));
        $this->assertFalse($security->isAllowedHost('example.com'));
        $this->assertFalse($security->isAllowedHost('evil.com'));
    }

    public function test_dynamic_config_persists_and_applies_runtime_overrides(): void
    {
        $dynamic = new DynamicConfigService();
        $saved = $dynamic->saveOverrides([
            'transport_driver' => 'sidecar',
            'sidecar_url' => 'http://127.0.0.1:9999',
            'http_proxy' => 'socks5://127.0.0.1:1080',
            'artifacts_mode' => 'subdomain',
            'usercontent_domain' => 'usercontent.example.com',
            'frame_domain' => 'frame.example.com',
            'redis_enabled' => 'disabled',
            'allowed_hosts' => 'claude.example.com, app.example.com',
        ]);

        $this->assertSame('sidecar', $saved['transport.driver']);
        $this->assertSame('sidecar', config('claude-mirror.transport.driver'));
        $this->assertSame('http://127.0.0.1:9999', config('claude-mirror.transport.sidecar_url'));
        $this->assertSame('socks5://127.0.0.1:1080', config('claude-mirror.http.proxy'));
        $this->assertSame('subdomain', config('claude-mirror.artifacts.mode'));
        $this->assertSame('usercontent.example.com', config('claude-mirror.artifacts.usercontent_domain'));
        $this->assertSame('frame.example.com', config('claude-mirror.artifacts.frame_domain'));
        $this->assertSame(['claude.example.com', 'app.example.com'], config('claude-mirror.allowed_hosts'));

        // Runtime host config overrides must NOT be clobbered by ensureApplied()
        config()->set('claude-mirror.admin.key', 'runtime-host-key');
        $dynamic->ensureApplied();
        $this->assertSame('runtime-host-key', config('claude-mirror.admin.key'));
        $this->assertSame('sidecar', config('claude-mirror.transport.driver'));
    }
}
