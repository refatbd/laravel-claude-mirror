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
        $this->assertInstanceOf(GuzzleTransport::class, $manager->driver());

        config()->set('claude-mirror.transport.driver', 'sidecar');
        $this->assertInstanceOf(SidecarTransport::class, $manager->driver());
    }

    public function test_guzzle_transport_reuses_persistent_default_client_for_keep_alive(): void
    {
        $transport = new GuzzleTransport();
        $first = $transport->clientInstance();
        $second = $transport->clientInstance();

        $this->assertSame($first, $second);
    }
}
