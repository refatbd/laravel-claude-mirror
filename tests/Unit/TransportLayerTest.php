<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Services\Transport\GuzzleTransport;
use Refatbd\LaravelClaudeMirror\Services\Transport\SidecarTransport;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class TransportLayerTest extends TestCase
{
    public function test_guzzle_transport_preserves_errors_and_streams_chunks(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'text/event-stream'], "event: ping\ndata: {}\n\n"),
            new Psr7Response(403, ['Content-Type' => 'text/html'], '<html><title>Just a moment...</title></html>'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $transport = new GuzzleTransport($client);
        $streamed = $transport->send('POST', 'https://claude.ai/api/organizations/org-1/completion', [
            'headers' => ['Cookie' => 'sessionKey=sk-ant-sid01-test'],
            'body' => '{"prompt":"hi"}',
            'stream' => true,
        ]);

        $this->assertSame(200, $streamed->statusCode());
        $this->assertSame('text/event-stream', $streamed->headerLine('Content-Type'));
        $chunks = [];
        $streamed->readStreamChunks(static function (string $chunk) use (&$chunks): void {
            $chunks[] = $chunk;
        });
        $this->assertSame("event: ping\ndata: {}\n\n", implode('', $chunks));

        $blocked = $transport->send('GET', 'https://claude.ai/api/organizations');
        $this->assertSame(403, $blocked->statusCode());
        $this->assertStringContainsString('Just a moment...', $blocked->body());
        $this->assertSame('sessionKey=sk-ant-sid01-test', $history[0]['request']->getHeaderLine('Cookie'));
    }

    public function test_sidecar_transport_forwards_relay_headers_proxy_and_streams(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $transport = new SidecarTransport('http://127.0.0.1:8789', 'chrome', $client);
        $res = $transport->send('POST', 'https://claude.ai/api/organizations/123/chat_conversations', [
            'headers' => [
                'Cookie' => 'sessionKey=sk-ant-sid01-abc',
                'Content-Type' => 'application/json',
            ],
            'body' => '{"name":"Test"}',
            'proxy' => 'socks5://127.0.0.1:1080',
            'impersonate' => 'chrome131',
        ]);

        $this->assertSame(200, $res->statusCode());
        $this->assertSame('{"ok":true}', $res->body());
        $sent = $history[0]['request'];
        $this->assertSame('http://127.0.0.1:8789/relay', (string) $sent->getUri());
        $this->assertSame('https://claude.ai/api/organizations/123/chat_conversations', $sent->getHeaderLine('X-Claude-Relay-Url'));
        $this->assertSame('POST', $sent->getHeaderLine('X-Claude-Relay-Method'));
        $this->assertSame('socks5://127.0.0.1:1080', $sent->getHeaderLine('X-Claude-Relay-Proxy'));
        $this->assertSame('chrome131', $sent->getHeaderLine('X-Claude-Relay-Impersonate'));
        $this->assertSame('sessionKey=sk-ant-sid01-abc', $sent->getHeaderLine('Cookie'));
    }

    public function test_container_resolves_configured_transport_driver(): void
    {
        $manager = $this->app->make(ClaudeTransportInterface::class);
        $this->assertInstanceOf(ClaudeTransportInterface::class, $manager);

        config()->set('claude-mirror.transport.driver', 'guzzle');
        $default = $manager->driver();
        $this->assertInstanceOf(GuzzleTransport::class, $default);

        config()->set('claude-mirror.transport.driver', 'php_stream');
        $stream = $manager->driver();
        $this->assertInstanceOf(GuzzleTransport::class, $stream);
        $this->assertNotSame($default, $stream);
        $this->assertSame($stream, $manager->driver());

        config()->set('claude-mirror.transport.driver', 'sidecar');
        $this->assertInstanceOf(SidecarTransport::class, $manager->driver());
    }

    public function test_php_stream_driver_sends_completion_over_http_1_1(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'text/event-stream'], "data: ok\n\n"),
        ]));
        $stack->push(Middleware::history($history));
        $transport = new GuzzleTransport(new Client(['handler' => $stack]), usePhpStreams: true);

        $response = $transport->send('POST', 'https://claude.ai/api/organizations/test/completion', [
            'stream' => true,
            'body' => '{"prompt":"test"}',
        ]);

        $this->assertSame('1.1', $history[0]['request']->getProtocolVersion());
        $this->assertTrue($history[0]['options']['stream']);
        $this->assertFalse($history[0]['options']['allow_redirects']);
        $this->assertSame('{"prompt":"test"}', (string) $history[0]['request']->getBody());
        $this->assertSame("data: ok\n\n", $response->body());
    }

    public function test_guzzle_transport_reuses_persistent_default_client_for_keep_alive(): void
    {
        $transport = new GuzzleTransport();
        $first = $transport->clientInstance();
        $second = $transport->clientInstance();

        $this->assertSame($first, $second);
    }

    public function test_guzzle_transport_uses_http2_only_for_non_streaming_https_requests(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Psr7Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
            new Psr7Response(200, ['Content-Type' => 'text/event-stream'], "data: ok\n\n"),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $transport = new GuzzleTransport($client);
        $transport->send('GET', 'https://claude.ai/api/organizations', ['stream' => false]);
        $transport->send('POST', 'https://claude.ai/api/organizations/org-1/completion', ['stream' => true, 'body' => '{}']);

        if (defined('CURL_HTTP_VERSION_2_0') || defined('CURL_HTTP_VERSION_2TLS')) {
            $this->assertSame('2.0', $history[0]['request']->getProtocolVersion());
        }
        $this->assertSame('1.1', $history[1]['request']->getProtocolVersion());
    }

    public function test_guzzle_transport_streams_via_native_curl_multi_handle(): void
    {
        if (!function_exists('curl_multi_init') || !function_exists('stream_socket_server')) {
            $this->markTestSkipped('cURL multi or stream_socket_server unavailable.');
        }

        $serverCode = <<<'PHP'
$srv = stream_socket_server("tcp://127.0.0.1:0", $errno, $err);
if (!$srv) { exit(1); }
$addr = stream_socket_get_name($srv, false);
echo $addr . "\n";
fflush(STDOUT);
$conn = @stream_socket_accept($srv, 5);
if ($conn) {
    fread($conn, 4096);
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nSet-Cookie: __cf_bm=edge_stream_1; Path=/\r\nConnection: close\r\n\r\n");
    fwrite($conn, "data: chunk1\n\n");
    fflush($conn);
    usleep(30000);
    fwrite($conn, "data: chunk2\n\n");
    fflush($conn);
    fclose($conn);
}
fclose($srv);
PHP;

        $proc = proc_open(
            [PHP_BINARY, '-r', $serverCode],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        $address = trim((string) fgets($pipes[1]));
        $this->assertNotSame('', $address);

        try {
            $transport = new GuzzleTransport();
            $res = $transport->send('POST', 'http://' . $address . '/v1/messages', [
                'stream' => true,
                'connect_timeout' => 3,
                'read_timeout' => 5,
                'headers' => ['Accept' => 'text/event-stream'],
                'body' => '{"ping":true}',
            ]);

            $this->assertSame(200, $res->statusCode());
            $this->assertSame('text/event-stream', $res->headerLine('Content-Type'));
            $this->assertStringContainsString('__cf_bm=edge_stream_1', $res->headerLine('Set-Cookie'));

            $chunks = [];
            $res->readStreamChunks(static function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            });
            $this->assertSame("data: chunk1\n\ndata: chunk2\n\n", implode('', $chunks));
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }

        // Verify connection error surface through sendWithCurlStream cleanly
        $this->expectException(\Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException::class);
        (new GuzzleTransport())->send('POST', 'http://' . $address . '/v1/messages', [
            'stream' => true,
            'connect_timeout' => 1,
            'read_timeout' => 2,
            'body' => '{"ping":true}',
        ]);
    }
}
