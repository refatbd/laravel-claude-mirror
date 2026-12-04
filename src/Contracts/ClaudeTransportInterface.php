<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Contracts;

use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;

interface ClaudeTransportInterface
{
    /**
     * Execute an HTTP request toward an upstream Claude origin.
     *
     * @param array{
     *     headers?: array<string, string>,
     *     body?: ?string,
     *     proxy?: ?string,
     *     timeout?: float|int,
     *     read_timeout?: float|int,
     *     connect_timeout?: float|int,
     *     verify_ssl?: bool,
     *     stream?: bool,
     *     impersonate?: ?string
     * } $options
     */
    public function send(string $method, string $url, array $options = []): TransportResponse;
}
