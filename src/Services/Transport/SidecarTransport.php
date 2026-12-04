<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;

/**
 * Relays upstream HTTP/SSE requests through a local curl_cffi TLS-impersonating sidecar
 * so requests match modern Chrome JA3/JA4 & HTTP/2 signatures.
 */
class SidecarTransport implements ClaudeTransportInterface
{
    protected ?Client $defaultClient = null;

    public function __construct(
        protected ?string $sidecarUrl = null,
        protected ?string $impersonate = null,
        protected ?Client $client = null
    ) {}

    public function send(string $method, string $url, array $options = []): TransportResponse
    {
        $baseUrl = rtrim((string) ($this->sidecarUrl ?: config('claude-mirror.transport.sidecar_url', 'http://127.0.0.1:8789')), '/');
        $impersonate = (string) ($options['impersonate'] ?? $this->impersonate ?: config('claude-mirror.transport.impersonate', 'chrome'));

        $client = $this->client ?? ($this->defaultClient ??= new Client([
            'http_errors' => false,
            'allow_redirects' => false,
        ]));

        $headers = [];
        if (!empty($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                $lower = strtolower((string) $name);
                if ($lower === 'host' || $lower === 'content-length') {
                    continue;
                }
                $headers[$name] = (string) $value;
            }
        }

        $headers['X-Claude-Relay-Url'] = $url;
        $headers['X-Claude-Relay-Method'] = strtoupper($method);
        $headers['X-Claude-Relay-Impersonate'] = $impersonate;

        $proxy = $options['proxy'] ?? config('claude-mirror.http.proxy');
        if (is_string($proxy) && trim($proxy) !== '') {
            $headers['X-Claude-Relay-Proxy'] = trim($proxy);
        }

        $guzzleOptions = [
            'http_errors' => false,
            'allow_redirects' => false,
            'headers' => $headers,
            'timeout' => (float) ($options['timeout'] ?? config('claude-mirror.http.timeout', 120)),
            'read_timeout' => (float) ($options['read_timeout'] ?? config('claude-mirror.http.read_timeout', 180)),
            'connect_timeout' => (float) ($options['connect_timeout'] ?? config('claude-mirror.http.connect_timeout', 15)),
            'stream' => (bool) ($options['stream'] ?? false),
        ];

        if (isset($options['body']) && is_string($options['body']) && $options['body'] !== '') {
            $guzzleOptions['body'] = $options['body'];
        }

        try {
            $response = $client->request('POST', $baseUrl . '/relay', $guzzleOptions);
        } catch (GuzzleException $e) {
            throw new UpstreamRequestException('Sidecar relay connection failed: ' . $e->getMessage(), 502, $e);
        }

        return TransportResponse::fromPsrResponse($response);
    }
}
