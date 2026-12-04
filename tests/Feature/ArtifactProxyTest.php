<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ArtifactProxyTest extends TestCase
{
    public function test_proxies_subpath_usercontent_and_frame_artifacts(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-artifact-test',
            'org_id' => 'org-art',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $url;
                return new TransportResponse(
                    200,
                    [
                        'Content-Type' => ['text/html; charset=utf-8'],
                        'X-Frame-Options' => ['DENY'],
                        'Content-Security-Policy' => ["frame-ancestors 'none'"],
                    ],
                    '<script src="https://www.claudeusercontent.com/runtime.js"></script>'
                );
            }
        });

        $uc = $this->get('/__claude_usercontent/assets/app.js');
        $uc->assertStatus(200);
        $this->assertSame('https://www.claudeusercontent.com/assets/app.js', $captured[0]);

        $frame = $this->get('/__claude_frame/art-123/index.html');
        $frame->assertStatus(200);
        $this->assertSame('https://art-123.frame.claudeusercontent.com/index.html', $captured[1]);
        $this->assertNull($frame->headers->get('X-Frame-Options'));
        $this->assertNull($frame->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('http://localhost/__claude_usercontent/runtime.js', (string) $frame->getContent());
    }

    public function test_rejects_malformed_frame_id_before_upstream_call(): void
    {
        $calls = 0;
        $this->app->instance(ClaudeTransportInterface::class, new class($calls) implements ClaudeTransportInterface {
            public function __construct(private int &$calls) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->calls++;
                return new TransportResponse(200, [], 'ok');
            }
        });

        $this->get('/__claude_frame/evil.com@x/index.html')->assertStatus(400);
        $this->get('/__claude_frame/UPPER_CASE/index.html')->assertStatus(400);
        $this->get('/__claude_frame/a..b/index.html')->assertStatus(400);
        $this->assertSame(0, $calls);
    }

    public function test_proxies_subdomain_mode_hosts(): void
    {
        config()->set('claude-mirror.artifacts.mode', 'subdomain');
        config()->set('claude-mirror.artifacts.usercontent_domain', 'uc.example.com');
        config()->set('claude-mirror.artifacts.frame_domain', 'frame.example.com');

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $url;
                return new TransportResponse(200, ['Content-Type' => ['text/html']], 'ok');
            }
        });

        $this->get('http://uc.example.com/bundle.js')->assertStatus(200);
        $this->assertSame('https://www.claudeusercontent.com/bundle.js', $captured[0]);

        $this->get('http://my-id9.frame.example.com/app')->assertStatus(200);
        $this->assertSame('https://my-id9.frame.claudeusercontent.com/app', $captured[1]);
    }

    public function test_allowed_hosts_permits_artifact_subdomains_and_rewrites_claude_links_to_main_origin(): void
    {
        config()->set('claude-mirror.allowed_hosts', ['claude.example.com']);
        config()->set('claude-mirror.routes.domain', 'claude.example.com');
        config()->set('claude-mirror.artifacts.mode', 'subdomain');
        config()->set('claude-mirror.artifacts.usercontent_domain', 'uc.example.com');
        config()->set('claude-mirror.artifacts.frame_domain', 'frame.example.com');

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/html']],
                    '<a href="https://claude.ai/new">Back</a>'
                );
            }
        });

        $frame = $this->get('http://art-99.frame.example.com/index.html');
        $frame->assertStatus(200);
        $this->assertStringContainsString('http://claude.example.com/new', (string) $frame->getContent());

        $this->get('http://evil.example.com/new')->assertStatus(421);
    }
}
