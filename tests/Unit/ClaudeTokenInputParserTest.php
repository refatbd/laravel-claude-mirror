<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use InvalidArgumentException;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenInputParser;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ClaudeTokenInputParserTest extends TestCase
{
    public function test_parses_raw_session_key(): void
    {
        $parser = new ClaudeTokenInputParser();
        $parsed = $parser->parse('  sk-ant-sid01-abcDEF_123-xyz  ');

        $this->assertSame('sk-ant-sid01-abcDEF_123-xyz', $parsed['session_key']);
        $this->assertNull($parsed['cf_clearance']);
        $this->assertNull($parsed['org_id']);
    }

    public function test_parses_http_cookie_header_with_cf_clearance_and_last_active_org(): void
    {
        $parser = new ClaudeTokenInputParser();
        $parsed = $parser->parse('Cookie: __cf_bm=ignored; sessionKey=sk-ant-sid01-cookie-val; cf_clearance=cf-clear-999; lastActiveOrg=org-uuid-1234');

        $this->assertSame('sk-ant-sid01-cookie-val', $parsed['session_key']);
        $this->assertSame('cf-clear-999', $parsed['cf_clearance']);
        $this->assertSame('org-uuid-1234', $parsed['org_id']);
    }

    public function test_parses_browser_cookie_json_export(): void
    {
        $json = json_encode([
            ['name' => 'otherCookie', 'value' => 'skip'],
            ['name' => 'sessionKey', 'value' => 'sk-ant-sid01-from-json'],
            ['name' => 'cf_clearance', 'value' => 'cf-from-json'],
            ['name' => 'lastActiveOrg', 'value' => 'org-from-json'],
        ], JSON_THROW_ON_ERROR);

        $parser = new ClaudeTokenInputParser();
        $parsed = $parser->parse($json);

        $this->assertSame('sk-ant-sid01-from-json', $parsed['session_key']);
        $this->assertSame('cf-from-json', $parsed['cf_clearance']);
        $this->assertSame('org-from-json', $parsed['org_id']);
    }

    public function test_rejects_empty_or_missing_session_key_input(): void
    {
        $parser = new ClaudeTokenInputParser();

        $this->expectException(InvalidArgumentException::class);
        $parser->parse('cf_clearance=only-clearance-no-session');
    }
}
