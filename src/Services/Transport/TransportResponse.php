<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Normalizes buffered and streaming upstream HTTP responses across Guzzle and Sidecar transports.
 */
class TransportResponse
{
    protected ?string $cachedBody = null;

    /**
     * @param array<string, array<int, string>> $headers
     */
    public function __construct(
        protected int $status,
        protected array $headers = [],
        protected StreamInterface|string|null $bodyStream = null,
        protected ?Closure $streamDriver = null
    ) {
        if (is_string($bodyStream)) {
            $this->cachedBody = $bodyStream;
        }
    }

    public static function fromPsrResponse(ResponseInterface $response): self
    {
        return new self(
            $response->getStatusCode(),
            $response->getHeaders(),
            $response->getBody()
        );
    }

    public function statusCode(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function headerLine(string $name): string
    {
        $needle = strtolower($name);
        foreach ($this->headers as $key => $values) {
            if (strtolower((string) $key) === $needle) {
                return implode(', ', array_map('strval', $values));
            }
        }

        return '';
    }

    public function body(): string
    {
        if ($this->cachedBody !== null) {
            return $this->cachedBody;
        }

        if ($this->streamDriver !== null) {
            $buf = '';
            $this->readStreamChunks(static function (string $chunk) use (&$buf): void {
                $buf .= $chunk;
            });
            $this->cachedBody = $buf;
            return $this->cachedBody;
        }

        if ($this->bodyStream instanceof StreamInterface) {
            $this->cachedBody = (string) $this->bodyStream;
            return $this->cachedBody;
        }

        return '';
    }

    /**
     * @param callable(string): void $onChunk
     */
    public function readStreamChunks(callable $onChunk, int $chunkSize = 4096): void
    {
        if ($this->cachedBody !== null) {
            if ($this->cachedBody !== '') {
                $onChunk($this->cachedBody);
            }
            return;
        }

        if ($this->streamDriver !== null) {
            $driver = $this->streamDriver;
            $this->streamDriver = null;
            $driver($onChunk);
            return;
        }

        if (!$this->bodyStream instanceof StreamInterface) {
            return;
        }

        while (!$this->bodyStream->eof()) {
            $chunk = $this->bodyStream->read($chunkSize);
            if ($chunk !== '') {
                $onChunk($chunk);
            }
        }
    }
}
