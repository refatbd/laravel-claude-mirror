<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ControlSuiteRoutesTest extends TestCase
{
    public function test_all_five_menu_pages_and_openapi_assets_render_cleanly(): void
    {
        $admin = $this->get('/claude-mirror/admin')->assertStatus(200);
        $admin->assertSee('Claude Web')
            ->assertSee('Playground')
            ->assertSee('API Docs')
            ->assertSee('Settings &amp; Admin Dashboard', false)
            ->assertSee('Help &amp; About', false)
            ->assertSee('Anthropic &amp; OpenAI API Gateway Configuration', false)
            ->assertSee('Runtime, Web Server &amp; Redis Readiness', false)
            ->assertSee('Dynamic Server, Proxy, Transport &amp; Redis Configuration', false)
            ->assertSee('Test Redis Connection')
            ->assertSee('Reset Overrides to .env Defaults');

        $playground = $this->get('/claude-mirror/playground')->assertStatus(200);
        $playground->assertSee('Anthropic Messages API Playground')
            ->assertSee('Settings &amp; Admin Dashboard', false);

        $docs = $this->get('/claude-mirror/api-docs')->assertStatus(200);
        $docs->assertSee('swagger-ui-bundle.js')
            ->assertSee('OpenAPI 3.1');

        $openapi = $this->getJson('/claude-mirror/openapi')->assertStatus(200);
        $openapi->assertJsonPath('openapi', '3.1.0')
            ->assertJsonStructure(['paths' => ['/v1/messages', '/v1/chat/completions', '/v1/models']]);

        $this->get('/claude-mirror/api-docs/swagger-ui.css')->assertStatus(200);

        $help = $this->get('/claude-mirror/help')->assertStatus(200);
        $helpHtml = (string) $help->getContent();
        $this->assertSame(1, preg_match('/<aside[^>]*class="toc"[^>]*>(.*?)<\/aside>/s', $helpHtml, $tocMatch));
        $this->assertGreaterThanOrEqual(10, preg_match_all('/href="#([a-z0-9-]+)"/i', $tocMatch[1], $anchorMatches));
        foreach ($anchorMatches[1] as $slug) {
            $this->assertSame(
                1,
                preg_match('/\bid="' . preg_quote($slug, '/') . '"/', $helpHtml),
                "Help TOC anchor #{$slug} must resolve to a matching id."
            );
        }

        $help->assertSee('scroll-margin-top', false)
            ->assertSee('IntersectionObserver', false)
            ->assertSee('Laravel Claude Mirror — Complete Reference, Setup &amp; Operations Guide', false)
            ->assertSee('claude-mirror:server')
            ->assertSee('Cookie-Editor')
            ->assertSee('Use Current Browser UA')
            ->assertSee('Pure PHP HTTP/2')
            ->assertSee('SaaS &amp; Multi-Tenant Integration Hooks', false)
            ->assertSee('Troubleshooting &amp; Error Resolution Matrix', false);
    }

    public function test_admin_reset_counters_reset_runtime_test_redis_diagnostics_and_cors_rate_limit(): void
    {
        $this->freezeTime();

        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-suite-test',
            'org_id' => 'org-suite-1',
            'status' => 'cooldown',
            'active_requests' => 4,
            'consecutive_errors' => 3,
            'last_error' => 'Timed out',
        ]);

        $this->post('/claude-mirror/admin/tokens/reset-counters')->assertRedirect('/claude-mirror/admin');
        $this->assertSame('active', $token->fresh()->status);
        $this->assertSame(0, (int) $token->fresh()->active_requests);

        $this->post('/claude-mirror/admin/settings', [
            '_gateway_controls' => '1',
            'pool_strategy' => 'random',
            'cors_enabled' => '1',
            'cors_allowed_origins' => 'https://console.example.com',
            'rate_limit_enabled' => '1',
            'rate_limit_max_attempts' => '2',
            'rate_limit_decay_seconds' => '60',
        ])->assertRedirect('/claude-mirror/admin');

        $this->getJson('/claude-mirror/diagnostics')
            ->assertStatus(200)
            ->assertJsonPath('runtime_settings.pool.strategy', 'random')
            ->assertJsonPath('pool.active', 1);

        $this->postJson('/claude-mirror/admin/runtime/test-redis', ['redis_host' => '127.0.0.1', 'redis_port' => 6379])
            ->assertStatus(200)
            ->assertJsonStructure(['ok', 'client', 'latency_ms']);

        // Dynamic CORS + Rate Limiting in action on /v1/models
        $opt = $this->call('OPTIONS', '/v1/models', [], [], [], ['HTTP_ORIGIN' => 'https://console.example.com']);
        $opt->assertStatus(204);
        $this->assertSame('https://console.example.com', $opt->headers->get('Access-Control-Allow-Origin'));

        $this->withHeaders(['Origin' => 'https://console.example.com'])->getJson('/v1/models')
            ->assertStatus(200)
            ->assertHeader('X-RateLimit-Limit', '2');
        $this->getJson('/v1/models')->assertStatus(200);
        $this->getJson('/v1/models')->assertStatus(429);

        // Reset DB overrides cleanly
        $this->post('/claude-mirror/admin/runtime/reset')->assertRedirect('/claude-mirror/admin');
        $this->assertSame(0, $this->getJson('/claude-mirror/diagnostics')->json('runtime_settings.overrides_active'));
    }
}
