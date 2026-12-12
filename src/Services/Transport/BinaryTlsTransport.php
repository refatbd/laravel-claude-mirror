<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;

/**
 * Executes upstream Claude requests via a standalone static TLS-impersonating binary
 * (`curl-impersonate` or a Go `utls` CLI helper) using `proc_open()`, avoiding any
 * persistent Python/Node sidecar daemon while matching Chrome TLS/HTTP2 fingerprints.
 */
class BinaryTlsTransport implements ClaudeTransportInterface
{
    public function send(string $method, string $url, array $options = []): TransportResponse
    {
        if (!function_exists('proc_open')) {
            throw new UpstreamRequestException('Binary TLS transport requires proc_open(), which is disabled on this PHP runtime.', 502);
        }

        $binary = trim((string) ($options['binary_path'] ?? config('claude-mirror.transport.binary_path', '')));
        if ($binary === '') {
            throw new UpstreamRequestException('Static TLS binary path is not configured (CLAUDE_MIRROR_TLS_BINARY).', 502);
        }

        $mode = strtolower(trim((string) ($options['binary_mode'] ?? config('claude-mirror.transport.binary_mode', 'auto'))));
        if ($mode === 'auto') {
            $mode = str_contains(strtolower(basename($binary)), 'utls') ? 'utls' : 'curl_impersonate';
        }

        return $mode === 'utls'
            ? $this->sendViaUtlsBinary($binary, $method, $url, $options)
            : $this->sendViaCurlImpersonate($binary, $method, $url, $options);
    }

    protected function sendViaCurlImpersonate(string $binary, string $method, string $url, array $options): TransportResponse
    {
        $method = strtoupper($method);
        $isStreaming = !empty($options['stream']);
        $timeout = (int) max($isStreaming ? 300 : 10, (float) ($options['timeout'] ?? config('claude-mirror.http.timeout', 120)));
        $connectTimeout = (int) max(5, (float) ($options['connect_timeout'] ?? config('claude-mirror.http.connect_timeout', 15)));

        $cmd = [$binary, '-sS', '-i', '--http2', '--max-time', (string) $timeout, '--connect-timeout', (string) $connectTimeout, '-X', $method];
        if ($isStreaming) {
            $cmd[] = '-N';
        }

        if (!($options['verify_ssl'] ?? config('claude-mirror.http.verify_ssl', true))) {
            $cmd[] = '-k';
        }

        $proxy = $options['proxy'] ?? config('claude-mirror.http.proxy');
        if (is_string($proxy) && trim($proxy) !== '') {
            $cmd[] = '-x';
            $cmd[] = trim($proxy);
        }

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $lowerHeaderKeys = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || trim($name) === '' || strtolower(trim($name)) === 'content-length') {
                continue;
            }
            $lowerHeaderKeys[strtolower(trim($name))] = true;
            $val = is_array($value) ? implode(', ', $value) : (string) $value;
            $cmd[] = '-H';
            $cmd[] = trim($name) . ': ' . str_replace(["\r", "\n"], ' ', $val);
        }
        // Strip curl-impersonate's built-in browser navigation headers on API/fetch requests
        // so Anthropic's cross-site/CSRF middleware does not reject them with cross_site_request.
        if (!isset($lowerHeaderKeys['sec-fetch-user'])) {
            $cmd[] = '-H';
            $cmd[] = 'Sec-Fetch-User:';
        }
        if (!isset($lowerHeaderKeys['upgrade-insecure-requests'])) {
            $cmd[] = '-H';
            $cmd[] = 'Upgrade-Insecure-Requests:';
        }
        if (!isset($lowerHeaderKeys['cache-control'])) {
            $cmd[] = '-H';
            $cmd[] = 'Cache-Control:';
        }

        $body = $options['body'] ?? null;
        $hasBody = is_string($body) && $body !== '' && !in_array($method, ['GET', 'HEAD'], true);
        if ($hasBody) {
            $cmd[] = '--data-binary';
            $cmd[] = '@-';
        }

        $cmd[] = $url;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new UpstreamRequestException("Failed to launch static TLS binary: {$binary}", 502);
        }

        try {
            if ($hasBody) {
                fwrite($pipes[0], $body);
            }
            fclose($pipes[0]);

            stream_set_blocking($pipes[1], true);

            $rawHead = '';
            $bodyBuffer = '';
            $headersParsed = false;
            $statusCode = 0;
            $parsedHeaders = [];
            $streamCallback = ($isStreaming && is_callable($options['stream'])) ? $options['stream'] : null;
            $deferStreamDriver = $isStreaming && $streamCallback === null;

            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }

                if (!$headersParsed) {
                    $rawHead .= $chunk;
                    while (($split = $this->findHeaderBodyBoundary($rawHead)) !== null) {
                        [$headBlock, $rest] = $split;
                        [$code, $hdrs] = $this->parseHeaderBlock($headBlock);
                        if (in_array($code, [100, 101, 102, 103], true) || ($code === 200 && stripos($headBlock, 'Connection established') !== false)) {
                            $rawHead = $rest;
                            continue;
                        }
                        $statusCode = $code;
                        $parsedHeaders = $hdrs;
                        $headersParsed = true;
                        if ($deferStreamDriver && $statusCode > 0 && $statusCode < 300) {
                            $initialBody = $rest;
                            return new TransportResponse($statusCode, $parsedHeaders, null, static function (callable $onChunk) use ($process, $pipes, $initialBody): void {
                                try {
                                    if ($initialBody !== '') {
                                        $onChunk($initialBody);
                                    }
                                    while (!feof($pipes[1])) {
                                        $nextChunk = fread($pipes[1], 8192);
                                        if ($nextChunk === false || $nextChunk === '') {
                                            continue;
                                        }
                                        $onChunk($nextChunk);
                                    }
                                } finally {
                                    @fclose($pipes[1]);
                                    @fclose($pipes[2]);
                                    @proc_terminate($process);
                                    @proc_close($process);
                                }
                            });
                        }
                        if ($rest !== '') {
                            if ($streamCallback !== null && $statusCode < 300) {
                                $streamCallback($rest, $statusCode, $parsedHeaders);
                            } else {
                                $bodyBuffer .= $rest;
                            }
                        }
                        break;
                    }
                } else {
                    if ($streamCallback !== null && $statusCode < 300) {
                        $streamCallback($chunk, $statusCode, $parsedHeaders);
                    } else {
                        $bodyBuffer .= $chunk;
                    }
                }
            }

            $stderr = trim((string) stream_get_contents($pipes[2]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            if ($statusCode === 0) {
                throw new UpstreamRequestException('Static TLS binary failed' . ($stderr !== '' ? ": {$stderr}" : " (exit {$exitCode})"), 502);
            }

            return new TransportResponse($statusCode, $parsedHeaders, $bodyBuffer);
        } catch (\Throwable $e) {
            if (is_resource($process)) {
                @proc_terminate($process);
                @proc_close($process);
            }
            if ($e instanceof UpstreamRequestException) {
                throw $e;
            }
            throw new UpstreamRequestException('Static TLS binary error: ' . $e->getMessage(), 502, $e);
        }
    }

    protected function sendViaUtlsBinary(string $binary, string $method, string $url, array $options): TransportResponse
    {
        $payload = json_encode([
            'method' => strtoupper($method),
            'url' => $url,
            'headers' => $options['headers'] ?? [],
            'body_b64' => is_string($options['body'] ?? null) ? base64_encode($options['body']) : '',
            'proxy' => $options['proxy'] ?? config('claude-mirror.http.proxy'),
            'timeout' => (int) ($options['timeout'] ?? config('claude-mirror.http.timeout', 120)),
            'impersonate' => (string) ($options['impersonate'] ?? config('claude-mirror.transport.impersonate', 'chrome')),
            'stream' => !empty($options['stream']),
        ], JSON_THROW_ON_ERROR);

        $process = @proc_open([$binary], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new UpstreamRequestException("Failed to launch Go uTLS binary: {$binary}", 502);
        }

        fwrite($pipes[0], $payload . "\n");
        fclose($pipes[0]);

        $rawOut = (string) stream_get_contents($pipes[1]);
        $stderr = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $decoded = json_decode($rawOut, true);
        if (!is_array($decoded) || !isset($decoded['status'])) {
            throw new UpstreamRequestException('Go uTLS binary returned invalid response' . ($stderr !== '' ? ": {$stderr}" : " (exit {$exitCode})"), 502);
        }

        $status = (int) $decoded['status'];
        $headers = is_array($decoded['headers'] ?? null) ? $decoded['headers'] : [];
        $body = isset($decoded['body_b64']) ? (string) base64_decode((string) $decoded['body_b64'], true) : (string) ($decoded['body'] ?? '');

        if (!empty($options['stream']) && is_callable($options['stream']) && $status < 300 && $body !== '') {
            ($options['stream'])($body, $status, $headers);
            return new TransportResponse($status, $headers, '');
        }

        return new TransportResponse($status, $headers, $body);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function findHeaderBodyBoundary(string $raw): ?array
    {
        $posCrLf = strpos($raw, "\r\n\r\n");
        $posLf = strpos($raw, "\n\n");
        if ($posCrLf !== false && ($posLf === false || $posCrLf < $posLf)) {
            return [substr($raw, 0, $posCrLf), substr($raw, $posCrLf + 4)];
        }
        if ($posLf !== false) {
            return [substr($raw, 0, $posLf), substr($raw, $posLf + 2)];
        }
        return null;
    }

    /**
     * @return array{0: int, 1: array<string, array<int, string>>}
     */
    private function parseHeaderBlock(string $block): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $block) ?: [];
        $status = 0;
        $headers = [];
        foreach ($lines as $i => $line) {
            if ($i === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#i', trim($line), $m)) {
                $status = (int) $m[1];
                continue;
            }
            if (str_contains($line, ':')) {
                [$name, $val] = explode(':', $line, 2);
                $name = trim($name);
                if ($name !== '') {
                    $headers[$name][] = trim($val);
                }
            }
        }
        return [$status, $headers];
    }
}
