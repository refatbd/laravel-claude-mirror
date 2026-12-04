<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;

class GuzzleTransport implements ClaudeTransportInterface
{
    protected ?Client $defaultClient = null;

    public function __construct(
        protected ?Client $client = null
    ) {}

    public function clientInstance(): Client
    {
        return $this->client ?? ($this->defaultClient ??= new Client([
            'http_errors' => false,
            'allow_redirects' => false,
        ]));
    }

    public function send(string $method, string $url, array $options = []): TransportResponse
    {
        $client = $this->clientInstance();

        $guzzleOptions = [
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => (float) ($options['timeout'] ?? config('claude-mirror.http.timeout', 120)),
            'read_timeout' => (float) ($options['read_timeout'] ?? config('claude-mirror.http.read_timeout', 180)),
            'connect_timeout' => (float) ($options['connect_timeout'] ?? config('claude-mirror.http.connect_timeout', 15)),
            'verify' => (bool) ($options['verify_ssl'] ?? config('claude-mirror.http.verify_ssl', true)),
            'stream' => (bool) ($options['stream'] ?? false),
        ];

        if (!empty($options['headers']) && is_array($options['headers'])) {
            $guzzleOptions['headers'] = $options['headers'];
        }

        if (isset($options['body']) && is_string($options['body']) && $options['body'] !== '') {
            $guzzleOptions['body'] = $options['body'];
        }

        $proxy = $options['proxy'] ?? config('claude-mirror.http.proxy');
        if (is_string($proxy) && trim($proxy) !== '') {
            $guzzleOptions['proxy'] = trim($proxy);
        }

        try {
            $response = $client->request(strtoupper($method), $url, $guzzleOptions);
        } catch (GuzzleException $e) {
            throw new UpstreamRequestException('Upstream Guzzle transport error: ' . $e->getMessage(), 502, $e);
        }

        return TransportResponse::fromPsrResponse($response);
    }
}
