<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeUrlRewriterTest extends TestCase
{
    public function test_rewrites_claude_ai_and_artifact_urls_in_subpath_mode(): void
    {
        $rewriter = new ClaudeUrlRewriter();
        $input = '{"api":"https://claude.ai/api/organizations","ws":"wss://claude.ai/ws/1","escaped":"https:\\/\\/claude.ai\\/new","uc":"https://www.claudeusercontent.com/assets/app.js","frame":"https://abc-123.frame.claudeusercontent.com/code/artifact/1"}';

        $output = $rewriter->rewriteText($input, 'http://127.0.0.1:8000', 'application/json', '', 'subpath');

        $this->assertStringContainsString('http://127.0.0.1:8000/api/organizations', $output);
        $this->assertStringContainsString('ws://127.0.0.1:8000/ws/1', $output);
        $this->assertStringContainsString('http:\\/\\/127.0.0.1:8000\\/new', $output);
        $this->assertStringContainsString('http://127.0.0.1:8000/__claude_usercontent/assets/app.js', $output);
        $this->assertStringContainsString('http://127.0.0.1:8000/__claude_frame/abc-123/code/artifact/1', $output);
    }

    public function test_rewrites_assets_proxy_anthropic_origin(): void
    {
        $rewriter = new ClaudeUrlRewriter();
        $html = '<link id="platform-files" rel="preload" href="https://assets-proxy.anthropic.com/claude-ai/v2/assets/v1/shell-files.json">';

        config()->set('claude-mirror.browser.proxy_cdn_assets', false);
        $direct = $rewriter->rewriteText($html, 'https://mirror.example.com', 'text/html');
        $this->assertStringContainsString('https://assets-proxy.anthropic.com/claude-ai/v2/assets/v1/shell-files.json', $direct);

        config()->set('claude-mirror.browser.proxy_cdn_assets', true);
        $proxied = $rewriter->rewriteText($html, 'https://mirror.example.com', 'text/html');
        $this->assertStringContainsString('https://mirror.example.com/__claude_assets_proxy/claude-ai/v2/assets/v1/shell-files.json', $proxied);
    }

    public function test_rewrites_upstream_api_prefixes_to_configured_custom_local_prefixes(): void
    {
        config()->set('claude-mirror.routes.api_prefix', 'claude-api');
        config()->set('claude-mirror.routes.edge_api_prefix', 'claude-edge');

        $rewriter = new ClaudeUrlRewriter();
        $input = '{"a":"https://claude.ai/api/organizations","e":"https://claude.ai/edge-api/bootstrap"}';
        $out = $rewriter->rewriteText($input, 'https://app.example.com', 'application/json', '/w/claude');

        $this->assertStringContainsString('https://app.example.com/claude-api/organizations', $out);
        $this->assertStringContainsString('https://app.example.com/claude-edge/bootstrap', $out);
    }

    public function test_rewrites_artifact_urls_in_subdomain_mode_and_applies_base_path(): void
    {
        config()->set('claude-mirror.artifacts.usercontent_domain', 'usercontent.example.com');
        config()->set('claude-mirror.artifacts.frame_domain', 'frame.example.com');

        $rewriter = new ClaudeUrlRewriter();
        $input = '<a href="https://claude.ai/new">New</a><iframe src="https://www.claudeusercontent.com/v1"></iframe><iframe src="https://art99.frame.claudeusercontent.com/index.html"></iframe><script src="https://claude.ai/api/bootstrap"></script>';

        $output = $rewriter->rewriteText($input, 'https://app.example.com', 'text/html', '/w/claude', 'subdomain');

        $this->assertStringContainsString('href="https://app.example.com/w/claude/new"', $output);
        $this->assertStringContainsString('src="https://usercontent.example.com/v1"', $output);
        $this->assertStringContainsString('src="https://art99.frame.example.com/index.html"', $output);
        $this->assertStringContainsString('src="https://app.example.com/api/bootstrap"', $output);
    }

    public function test_scrubs_accidental_session_keys_from_rewritten_payloads(): void
    {
        $rewriter = new ClaudeUrlRewriter();
        $output = $rewriter->rewriteText('{"token":"sk-ant-sid01-leak999_ABC"}', 'http://127.0.0.1:8000', 'text/html');

        $this->assertStringNotContainsString('sk-ant-sid01-leak999_ABC', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
    }

    public function test_rewrites_a_claude_ai_and_artifact_mount_root_relative_paths(): void
    {
        $rewriter = new ClaudeUrlRewriter();

        $mainHtml = '<iframe src="https://a.claude.ai/isolated-segment.html?v=1"></iframe>';
        $mainOut = $rewriter->rewriteText($mainHtml, 'http://127.0.0.1:8000', 'text/html', '', 'subpath');
        $this->assertStringContainsString('http://127.0.0.1:8000/__claude_a/isolated-segment.html?v=1', $mainOut);

        $ucHtml = '<link rel="stylesheet" href="/_next/static/chunks/app.css"/><script src="/_next/static/chunks/main.js"></script><script>self.__next_f.push([1,"1:\"/_next/static/chunks/page.js\"\\n\\"/libs/mermaid.min.js\\"\\n\\"/api/convert-pdf\\"\\n\"allowedParentOrigins\":[\"https://claude.ai\",\"https://preview.claude.ai\"]"])</script><script src="/__claude_usercontent/_next/static/already.js"></script>';
        $ucOut = $rewriter->rewriteText($ucHtml, 'https://app.example.com', 'text/html', '/w/claude', 'subpath', '/__claude_usercontent');

        $this->assertStringContainsString('href="/__claude_usercontent/_next/static/chunks/app.css"', $ucOut);
        $this->assertStringContainsString('src="/__claude_usercontent/_next/static/chunks/main.js"', $ucOut);
        $this->assertStringContainsString('/__claude_usercontent/_next/static/chunks/page.js', $ucOut);
        $this->assertStringContainsString('/__claude_usercontent/libs/mermaid.min.js', $ucOut);
        $this->assertStringContainsString('/__claude_usercontent/api/convert-pdf', $ucOut);
        $this->assertStringContainsString('\\"allowedParentOrigins\\":[\\"https://app.example.com\\"', $ucOut);
        $this->assertStringContainsString('/__claude_usercontent/_next/static/already.js', $ucOut);
        $this->assertStringNotContainsString('/__claude_usercontent/__claude_usercontent', $ucOut);
    }
}
