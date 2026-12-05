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

    public function test_parses_cookie_json_with_utf8_bom_routing_hint_name_and_session_key_v3_fallback(): void
    {
        $jwtPayload = rtrim(strtr(base64_encode('{"name":"Refat","sub":"user-1"}'), '+/', '-_'), '=');
        $routingHint = 'sk-ant-rh-eyJhbGciOiJFUzI1NiJ9.' . $jwtPayload . '.sig';

        $json = "\xEF\xBB\xBF" . json_encode([
            ['name' => 'routingHint', 'value' => $routingHint],
            ['name' => 'lastActiveOrg', 'value' => '653b7a3b-9585-4ea6-9080-b9c1dd11eaa4'],
            ['name' => 'sessionKeyV3', 'value' => 'sk-ant-sid02-v3-only-token'],
        ], JSON_THROW_ON_ERROR);

        $parser = new ClaudeTokenInputParser();
        $parsed = $parser->parse($json);

        $this->assertSame('sk-ant-sid02-v3-only-token', $parsed['session_key']);
        $this->assertSame('653b7a3b-9585-4ea6-9080-b9c1dd11eaa4', $parsed['org_id']);
        $this->assertSame('Refat', $parsed['name']);
    }

    public function test_parses_wrapped_json_curl_http_headers_and_netscape_cookies_txt(): void
    {
        $parser = new ClaudeTokenInputParser();

        $wrapped = json_encode([
            'url' => 'https://claude.ai',
            'userAgent' => 'Mozilla/5.0 WrappedAgent',
            'cookies' => [
                ['name' => 'sessionKey', 'value' => 'sk-ant-sid02-wrapped'],
                ['name' => 'cf_clearance', 'value' => 'cf-wrap-1'],
            ],
        ], JSON_THROW_ON_ERROR);
        $p1 = $parser->parse($wrapped);
        $this->assertSame('sk-ant-sid02-wrapped', $p1['session_key']);
        $this->assertSame('cf-wrap-1', $p1['cf_clearance']);
        $this->assertSame('Mozilla/5.0 WrappedAgent', $p1['user_agent']);

        $curl = "curl 'https://claude.ai/api/organizations' \\\n  -H 'user-agent: Mozilla/5.0 CurlChrome/134' \\\n  -H 'cookie: sessionKey=sk-ant-sid02-curl; cf_clearance=cf-curl; lastActiveOrg=org-curl'";
        $p2 = $parser->parse($curl);
        $this->assertSame('sk-ant-sid02-curl', $p2['session_key']);
        $this->assertSame('cf-curl', $p2['cf_clearance']);
        $this->assertSame('org-curl', $p2['org_id']);
        $this->assertSame('Mozilla/5.0 CurlChrome/134', $p2['user_agent']);

        $headers = "GET /new HTTP/2\nHost: claude.ai\nUser-Agent: Mozilla/5.0 HeaderUA\nCookie: sessionKey=sk-ant-sid02-hdr; lastActiveOrg=org-hdr\n";
        $p3 = $parser->parse($headers);
        $this->assertSame('sk-ant-sid02-hdr', $p3['session_key']);
        $this->assertSame('org-hdr', $p3['org_id']);
        $this->assertSame('Mozilla/5.0 HeaderUA', $p3['user_agent']);

        $netscape = "# Netscape HTTP Cookie File\n.claude.ai\tTRUE\t/\tTRUE\t1798791444\tsessionKey\tsk-ant-sid02-netscape\n.claude.ai\tTRUE\t/\tTRUE\t1798791444\tlastActiveOrg\torg-netscape\n";
        $p4 = $parser->parse($netscape);
        $this->assertSame('sk-ant-sid02-netscape', $p4['session_key']);
        $this->assertSame('org-netscape', $p4['org_id']);
    }
}
