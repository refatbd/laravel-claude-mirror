<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorConversation;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class RuntimeAndGatewaySecurityTest extends TestCase
{
    protected function tearDown(): void
    {
        ClaudeMirror::authenticateApiKeyUsing(null);
        parent::tearDown();
    }

    public function test_conversation_model_persists_and_decodes_messages(): void
    {
        $conv = ClaudeMirrorConversation::create([
            'conversation_id' => 'cm-conv-1',
            'upstream_conversation_uuid' => '11111111-1111-4111-8111-111111111111',
            'org_id' => 'org-1',
            'model' => 'claude-sonnet-5-5',
            'title' => 'First Chat',
            'request_count' => 2,
            'last_active_at' => now(),
        ]);
        $conv->setMessages([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Hi there!'],
        ]);
        $conv->save();

        $fresh = $conv->fresh();
        $this->assertNotNull($fresh);
        $this->assertCount(2, $fresh->getMessages());
        $this->assertSame('Hi there!', $fresh->getMessages()[1]['content']);
    }

    public function test_dynamic_config_persists_runtime_overrides_redacts_secrets_and_resets(): void
    {
        /** @var DynamicConfigService $dynamic */
        $dynamic = $this->app->make(DynamicConfigService::class);

        $dynamic->saveOverrides([
            'redis_enabled' => 'disabled',
            'redis_client' => 'predis',
            'redis_url' => 'redis://user:supersecret@127.0.0.1:6379/2',
            'redis_password' => 'secret-pass',
            'server_platform' => 'webuzo',
            'server_force_https' => 'true',
            'pool_strategy' => 'random',
            'cors_enabled' => true,
            'cors_allowed_origins' => 'https://app.example.com',
            'rate_limit_enabled' => true,
            'rate_limit_max_attempts' => 90,
            'rate_limit_decay_seconds' => 30,
        ]);

        $state = $dynamic->publicState();
        $this->assertGreaterThanOrEqual(10, $state['overrides_active']);
        $this->assertSame('disabled', $state['redis']['enabled']);
        $this->assertSame('predis', $state['redis']['client']);
        $this->assertStringNotContainsString('supersecret', $state['redis']['url']);
        $this->assertTrue($state['redis']['has_password']);
        $this->assertSame('webuzo', $state['server']['platform']);
        $this->assertSame('true', $state['server']['force_https']);
        $this->assertSame('random', $state['pool']['strategy']);
        $this->assertTrue($state['rate_limit']['enabled']);
        $this->assertSame(90, $state['rate_limit']['max_attempts']);

        $dynamic->saveOverrides(['clear_redis_password' => true]);
        $this->assertFalse($dynamic->publicState()['redis']['has_password']);

        $dynamic->resetOverrides();
        $this->assertSame(0, $dynamic->publicState()['overrides_active']);
        $this->assertSame('auto', config('claude-mirror.server.platform'));
        $this->assertSame('least_busy', config('claude-mirror.pool.strategy'));
    }

    public function test_security_service_supports_api_key_x_api_key_custom_hook_and_control_cookie(): void
    {
        /** @var SecurityService $security */
        $security = $this->app->make(SecurityService::class);
        config()->set('claude-mirror.api_key', 'sk-claude-test-123, sk-claude-test-456');

        $anon = Request::create('/v1/messages', 'POST');
        $this->assertFalse($security->authorizePublicApi($anon));
        $this->assertFalse($security->authorizeControlEndpoint($anon));

        $xKeyReq = Request::create('/v1/messages', 'POST', [], [], [], ['HTTP_X_API_KEY' => 'sk-claude-test-456']);
        $this->assertTrue($security->authorizePublicApi($xKeyReq));

        $bearerReq = Request::create('/v1/chat/completions', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer sk-claude-test-123']);
        $this->assertTrue($security->authorizePublicApi($bearerReq));
        $this->assertTrue($security->authorizeControlEndpoint($bearerReq));

        $cookieVal = $security->issueControlCookieValue();
        $cookieReq = Request::create('/v1/messages', 'POST', [], [SecurityService::CONTROL_COOKIE_NAME => $cookieVal]);
        $this->assertTrue($security->authorizePublicApi($cookieReq));

        ClaudeMirror::authenticateApiKeyUsing(static function (string $key): ?array {
            return $key === 'saas-user-key' ? ['user_id' => 99] : null;
        });

        $saasReq = Request::create('/v1/messages', 'POST', [], [], [], ['HTTP_X_API_KEY' => 'saas-user-key']);
        $this->assertTrue($security->authorizePublicApi($saasReq));
        $this->assertSame(['user_id' => 99], $saasReq->attributes->get('claude_mirror.auth_context'));

        $badSaasReq = Request::create('/v1/messages', 'POST', [], [], [], ['HTTP_X_API_KEY' => 'invalid-saas-key']);
        $this->assertFalse($security->authorizePublicApi($badSaasReq));

        config()->set('claude-mirror.server.force_https', true);
        $httpReq = Request::create('http://claude.example.com/new', 'GET');
        $this->assertTrue($security->isSecureRequest($httpReq));
        $this->assertSame('https://claude.example.com', $security->resolveOrigin($httpReq));
    }

    public function test_cache_diagnostics_and_token_pool_counter_reset_work_without_redis_extension(): void
    {
        /** @var MirrorCache $cache */
        $cache = $this->app->make(MirrorCache::class);
        $this->assertSame(1, $cache->increment('test:counter'));
        $this->assertSame(3, $cache->increment('test:counter', 2));

        $diag = $cache->diagnostics();
        $this->assertTrue($diag['cache_operational']);
        $this->assertArrayHasKey('redis_mode', $diag);
        $this->assertArrayHasKey('locks_supported', $diag);

        $probe = $cache->testRedisConnection(['host' => '127.0.0.1', 'port' => 6379]);
        $this->assertIsBool($probe['ok']);
        $this->assertArrayHasKey('client', $probe);

        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-reset-test',
            'org_id' => 'org-r1',
            'status' => 'cooldown',
            'active_requests' => 3,
            'consecutive_errors' => 4,
            'cooldown_until' => now()->addMinutes(5),
            'last_error' => 'Temporary limit',
        ]);

        /** @var ClaudeTokenPoolManager $pool */
        $pool = $this->app->make(ClaudeTokenPoolManager::class);
        $pool->resetCounters();

        $fresh = $token->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame(0, (int) $fresh->active_requests);
        $this->assertSame(0, (int) $fresh->consecutive_errors);
        $this->assertNull($fresh->cooldown_until);
        $this->assertNull($fresh->last_error);
    }

    public function test_production_playground_and_empty_api_key_fail_closed_without_bypass(): void
    {
        /** @var SecurityService $security */
        $security = $this->app->make(SecurityService::class);
        config()->set('claude-mirror.api_key', '');
        config()->set('claude-mirror.admin.key', '');

        try {
            $this->app->detectEnvironment(static fn (): string => 'production');

            $anonApi = Request::create('/v1/messages', 'POST');
            $this->assertFalse($security->authorizePublicApi($anonApi));
            $this->assertFalse($security->authorizeControlEndpoint($anonApi));

            // Playground must fail closed when no admin key/authorizer is configured in production
            $playgroundDenied = $this->get('/claude-mirror/playground');
            $playgroundDenied->assertStatus(403);
            $this->assertNull(collect($playgroundDenied->headers->getCookies())
                ->first(static fn ($c): bool => $c->getName() === SecurityService::CONTROL_COOKIE_NAME));

            // When admin key IS configured, anonymous Playground visitors redirect to login with zero control cookie
            config()->set('claude-mirror.admin.key', 'prod-admin-secret');
            $playgroundRedirect = $this->get('/claude-mirror/playground');
            $playgroundRedirect->assertRedirect('/claude-mirror/admin/login');
            $this->assertNull(collect($playgroundRedirect->headers->getCookies())
                ->first(static fn ($c): bool => $c->getName() === SecurityService::CONTROL_COOKIE_NAME));

            // Authenticated admin receives control cookie on Playground and may run Playground /v1 calls
            $loginRes = $this->post('/claude-mirror/admin/login', ['admin_key' => 'prod-admin-secret']);
            $adminCookie = collect($loginRes->headers->getCookies())
                ->first(static fn ($c): bool => $c->getName() === SecurityService::ADMIN_COOKIE);
            $this->assertNotNull($adminCookie);

            $authedPlayground = $this->withUnencryptedCookie(SecurityService::ADMIN_COOKIE, (string) $adminCookie->getValue())
                ->get('/claude-mirror/playground');
            $authedPlayground->assertStatus(200);
            $controlCookie = collect($authedPlayground->headers->getCookies())
                ->first(static fn ($c): bool => $c->getName() === SecurityService::CONTROL_COOKIE_NAME);
            $this->assertNotNull($controlCookie);

            $controlApiReq = Request::create('/v1/messages', 'POST', [], [
                SecurityService::CONTROL_COOKIE_NAME => (string) $controlCookie->getValue(),
            ]);
            $this->assertTrue($security->authorizePublicApi($controlApiReq));
            $this->assertTrue($security->authorizeControlEndpoint($controlApiReq));
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }
}
