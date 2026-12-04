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
        $this->assertStringContainsString('document.currentScript.parentNode.removeChild(document.currentScript)', $patched);
    }
}
