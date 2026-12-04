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

    public function test_rewrites_usercontent_root_relative_next_and_libs_and_proxies_a_claude_ai(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-artifact-mount',
            'org_id' => 'org-mount',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = $url;
                if (str_contains($url, 'a.claude.ai')) {
                    return new TransportResponse(
                        200,
                        [
                            'Content-Type' => ['text/html'],
                            'Content-Security-Policy' => ["frame-ancestors https://claude.ai"],
                            'X-Frame-Options' => ['SAMEORIGIN'],
                        ],
                        '<!doctype html><html><head></head><body>pixel</body></html>'
                    );
                }
                if (str_ends_with($url, '/_next/static/chunks/turbopack.js')) {
                    return new TransportResponse(
                        200,
                        ['Content-Type' => ['application/javascript']],
                        'const lib="/libs/mermaid.min.js";const base="/_next/";'
                    );
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/html; charset=utf-8']],
                    '<!doctype html><html><head><link rel="stylesheet" href="/_next/static/chunks/uc.css"><script src="/_next/static/chunks/turbopack.js"></script></head><body><script>var cfg={"allowedParentOrigins":["https://claude.ai"]};</script></body></html>'
                );
            }
        });

        $ucHtml = $this->get('/__claude_usercontent/?domain=127.0.0.1&contentType=image%2Fsvg%2Bxml');
        $ucHtml->assertStatus(200);
        $ucBody = (string) $ucHtml->getContent();
        $this->assertStringContainsString('href="/__claude_usercontent/_next/static/chunks/uc.css"', $ucBody);
        $this->assertStringContainsString('src="/__claude_usercontent/_next/static/chunks/turbopack.js"', $ucBody);
        $this->assertStringContainsString('TURBOPACK_CHUNK_BASE_PATH', $ucBody);
        $this->assertStringContainsString('/__claude_usercontent/_next/', $ucBody);
        $this->assertStringContainsString('"allowedParentOrigins":["http://localhost"]', $ucBody);

        $js1 = $this->get('/__claude_usercontent/_next/static/chunks/turbopack.js');
        $js1->assertStatus(200);
        $this->assertStringContainsString('/__claude_usercontent/libs/mermaid.min.js', (string) $js1->getContent());
        $this->assertStringContainsString('immutable', strtolower((string) $js1->headers->get('Cache-Control')));

        $js2 = $this->get('/__claude_usercontent/_next/static/chunks/turbopack.js');
        $js2->assertStatus(200);
        $this->assertCount(2, $captured);

        $aClaude = $this->get('/__claude_a/isolated-segment.html?v=1');
        $aClaude->assertStatus(200);
        $this->assertSame('https://a.claude.ai/isolated-segment.html?v=1', $captured[2]);
        $this->assertNull($aClaude->headers->get('Content-Security-Policy'));
        $this->assertNull($aClaude->headers->get('X-Frame-Options'));
    }

    public function test_convert_pdf_forwards_token_header_without_leaking_session_cookie_or_cooling_down_on_401(): void
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-convert-pdf-secret',
            'org_id' => 'org-pdf',
            'status' => 'active',
        ]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'options' => $options];

                $hdrs = array_change_key_case($options['headers'] ?? [], CASE_LOWER);
                if (($hdrs['x-convert-pdf-token'] ?? null) !== 'tok-valid-123') {
                    return new TransportResponse(
                        401,
                        ['Content-Type' => ['application/json']],
                        '{"error":"Missing or invalid conversion token"}'
                    );
                }

                return new TransportResponse(
                    200,
                    ['Content-Type' => ['application/pdf']],
                    '%PDF-1.4 mock-docx-converted'
                );
            }
        });

        $fail = $this->call(
            'POST',
            '/__claude_usercontent/api/convert-pdf',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'HTTP_X_CONVERT_PDF_TOKEN' => 'tok-bad',
            ],
            'PK-docx-binary-1'
        );
        $fail->assertStatus(401);
        $this->assertSame('active', $token->fresh()->status);
        $this->assertNull($token->fresh()->cooldown_until);
        $this->assertSame(0, (int) $token->fresh()->total_requests);

        $ok = $this->call(
            'POST',
            '/__claude_usercontent/api/convert-pdf',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'HTTP_X_CONVERT_PDF_TOKEN' => 'tok-valid-123',
            ],
            'PK-docx-binary-2'
        );
        $ok->assertStatus(200);
        $this->assertSame('%PDF-1.4 mock-docx-converted', (string) $ok->getContent());

        $this->assertCount(2, $captured);
        $sentHeaders = array_change_key_case($captured[1]['options']['headers'], CASE_LOWER);
        $this->assertSame('tok-valid-123', $sentHeaders['x-convert-pdf-token'] ?? null);
        $this->assertArrayNotHasKey('cookie', $sentHeaders);
        $this->assertSame('PK-docx-binary-2', $captured[1]['options']['body']);
    }
}
