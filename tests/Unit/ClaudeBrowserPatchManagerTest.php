<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use Refatbd\LaravelClaudeMirror\Services\ClaudeBrowserPatchManager;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeBrowserPatchManagerTest extends TestCase
{
    public function test_strips_restrictive_headers_and_preserves_or_strips_frame_options(): void
    {
        $patcher = new ClaudeBrowserPatchManager();
        $rawHeaders = [
            'Content-Type' => ['text/html; charset=utf-8'],
            'Content-Security-Policy' => ["default-src 'self'"],
            'Strict-Transport-Security' => ['max-age=31536000'],
            'Alt-Svc' => ['h3=":443"'],
            'Set-Cookie' => ['sessionKey=secret'],
            'X-Frame-Options' => ['SAMEORIGIN'],
            'Content-Encoding' => ['gzip'],
        ];

        $normal = $patcher->cleanHeaders($rawHeaders, false);
        $this->assertArrayHasKey('Content-Type', $normal);
        $this->assertArrayHasKey('X-Frame-Options', $normal);
        $this->assertArrayNotHasKey('Content-Security-Policy', $normal);
        $this->assertArrayNotHasKey('Strict-Transport-Security', $normal);
        $this->assertArrayNotHasKey('Alt-Svc', $normal);
        $this->assertArrayNotHasKey('Set-Cookie', $normal);
        $this->assertArrayNotHasKey('Content-Encoding', $normal);

        $iframeAllowed = $patcher->cleanHeaders($rawHeaders, true);
        $this->assertArrayNotHasKey('X-Frame-Options', $iframeAllowed);
    }

    public function test_injects_early_patch_inside_head_before_app_scripts(): void
    {
        $patcher = new ClaudeBrowserPatchManager();
        $html = '<!doctype html><html><head><script src="https://claude.ai/_next/static/app.js"></script></head><body>Hi</body></html>';

        $patched = $patcher->patchHtml($html, 'https://mirror.example.com', '/w/claude', 'subpath');

        $patchPos = strpos($patched, '<script data-claude-mirror-patch="early">');
        $appScriptPos = strpos($patched, '/_next/static/app.js');

        $this->assertNotFalse($patchPos);
        $this->assertNotFalse($appScriptPos);
        $this->assertLessThan($appScriptPos, $patchPos);
        $this->assertStringContainsString('window.Worker', $patched);
        $this->assertStringContainsString('proxyCdnAssets', $patched);
        $this->assertStringContainsString('XMLHttpRequest', $patched);
        $this->assertStringContainsString('__claude_frame', $patched);
        $this->assertStringContainsString('HTMLIFrameElement', $patched);
        $this->assertStringContainsString('MutationObserver', $patched);
        $this->assertStringContainsString('postMessage', $patched);
        $this->assertStringContainsString('MessageEvent', $patched);
        $this->assertStringContainsString('__claude_a', $patched);
        $this->assertStringContainsString('document.currentScript.parentNode.removeChild(document.currentScript)', $patched);
    }

    public function test_injects_turbopack_chunk_base_path_for_artifact_mount_prefix(): void
    {
        $patcher = new ClaudeBrowserPatchManager();
        $html = '<!doctype html><html><head><script src="/_next/static/chunks/turbopack.js"></script></head><body>Hi</body></html>';

        $patched = $patcher->patchHtml($html, 'http://127.0.0.1:8000', '', 'subpath', '/__claude_usercontent');

        $this->assertStringContainsString('window.TURBOPACK_CHUNK_BASE_PATH', $patched);
        $this->assertStringContainsString('/__claude_usercontent/_next/', $patched);
        $this->assertStringContainsString('history.replaceState', $patched);
        $this->assertStringContainsString('</script><script src="/__claude_usercontent/_next/static/chunks/turbopack.js">', $patched);
        $this->assertStringContainsString('<head><script data-claude-mirror-patch="early">', $patched);
    }

    public function test_early_patch_preserves_native_window_post_message_so_iframe_message_event_source_is_intact(): void
    {
        $patcher = new ClaudeBrowserPatchManager();
        $html = '<!doctype html><html><head><title>Test</title></head><body>Hi</body></html>';

        $patched = $patcher->patchHtml($html, 'http://127.0.0.1:8000', '', 'subpath');

        $this->assertStringNotContainsString('wrapPostMessageOnWin(window)', $patched);
        $this->assertStringNotContainsString('wrapPostMessageOnWin(Window.prototype)', $patched);
        $this->assertStringContainsString('wrapPostMessageOnWin(cw)', $patched);
    }

    public function test_early_patch_respects_block_telemetry_setting_for_noop_paths_and_hosts(): void
    {
        $patcher = new ClaudeBrowserPatchManager();
        $html = '<!doctype html><html><head><title>Tel</title></head><body>Hi</body></html>';

        config()->set('claude-mirror.browser.block_telemetry', true);
        $blocked = $patcher->patchHtml($html, 'http://127.0.0.1:8000', '', 'subpath');
        $this->assertStringContainsString('/api/v2/rum', $blocked);
        $this->assertStringContainsString('/api/mojito/v1', $blocked);
        $this->assertStringContainsString('/api/event_logging/', $blocked);
        $this->assertStringContainsString('statsig.anthropic.com', $blocked);

        config()->set('claude-mirror.browser.block_telemetry', false);
        $allowed = $patcher->patchHtml($html, 'http://127.0.0.1:8000', '', 'subpath');
        $this->assertStringContainsString('var blockTelemetry = false;', $allowed);
    }
}
