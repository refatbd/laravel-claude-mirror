<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;

/**
 * Dynamically dispatches to the active transport driver (`guzzle` or `sidecar`)
 * per call so runtime DB overrides work inside persistent Octane/route-cached workers.
 */
class TransportManager implements ClaudeTransportInterface
{
    public function __construct(
        protected GuzzleTransport $guzzle,
        protected SidecarTransport $sidecar
    ) {}

    public function driver(): ClaudeTransportInterface
    {
        $name = strtolower(trim((string) config('claude-mirror.transport.driver', 'guzzle')));
        return $name === 'sidecar' ? $this->sidecar : $this->guzzle;
    }

    public function send(string $method, string $url, array $options = []): TransportResponse
    {
        return $this->driver()->send($method, $url, $options);
    }
}
