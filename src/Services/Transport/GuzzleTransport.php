<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;

class GuzzleTransport implements ClaudeTransportInterface
{
    protected ?Client $defaultClient = null;

    public function __construct(
        protected ?Client $client = null,
        protected bool $usePhpStreams = false
    ) {}

    public function clientInstance(): Client
    {
        return $this->client ?? ($this->defaultClient ??= new Client([
            'http_errors' => false,
            'allow_redirects' => false,
            'handler' => $this->usePhpStreams ? HandlerStack::create(new StreamHandler()) : null,
        ]));
    }

    public function send(string $method, string $url, array $options = []): TransportResponse
    {
        $isStreaming = (bool) ($options['stream'] ?? false);
        if ($isStreaming
            && !$this->usePhpStreams
            && $this->client === null
            && ($options['use_curl_stream'] ?? true) === true
            && function_exists('curl_multi_init')
            && function_exists('curl_init')
        ) {
            return $this->sendWithCurlStream($method, $url, $options);
        }

        $client = $this->clientInstance();

        $guzzleOptions = [
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => (float) ($options['timeout'] ?? config('claude-mirror.http.timeout', 120)),
            'read_timeout' => (float) ($options['read_timeout'] ?? config('claude-mirror.http.read_timeout', 180)),
            'connect_timeout' => (float) ($options['connect_timeout'] ?? config('claude-mirror.http.connect_timeout', 15)),
            'verify' => (bool) ($options['verify_ssl'] ?? config('claude-mirror.http.verify_ssl', true)),
            'stream' => $isStreaming,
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

        if ($this->usePhpStreams) {
            $guzzleOptions['version'] = '1.1';
        } elseif (!$isStreaming && str_starts_with(strtolower($url), 'https://') && (defined('CURL_HTTP_VERSION_2_0') || defined('CURL_HTTP_VERSION_2TLS'))) {
            $guzzleOptions['version'] = $options['version'] ?? '2.0';
        } elseif (!empty($options['version'])) {
            $guzzleOptions['version'] = (string) $options['version'];
        }

        try {
            $response = $client->request(strtoupper($method), $url, $guzzleOptions);
        } catch (GuzzleException $e) {
            throw new UpstreamRequestException('Upstream Guzzle transport error: ' . $e->getMessage(), 502, $e);
        }

        return TransportResponse::fromPsrResponse($response);
    }

    /**
     * Streams HTTP/SSE responses directly via libcurl multi-handle so HTTPS requests keep
     * HTTP/2 ALPN TLS instead of falling back to Guzzle's HTTP/1.1 StreamHandler.
     *
     * @param array<string, mixed> $options
     */
    protected function sendWithCurlStream(string $method, string $url, array $options): TransportResponse
    {
        $ch = curl_init($url);
        $mh = curl_multi_init();
        if ($ch === false || $mh === false) {
            if ($ch !== false) {
                curl_close($ch);
            }
            if ($mh !== false) {
                curl_multi_close($mh);
            }
            throw new UpstreamRequestException('Upstream Guzzle transport error: Unable to initialize cURL stream handles.', 502);
        }

        $cleanupGuard = new class ($mh, $ch) {
            public bool $closed = false;

            public function __construct(public mixed $mh, public mixed $ch) {}

            public function close(): void
            {
                if ($this->closed) {
                    return;
                }
                $this->closed = true;
                if ($this->ch) {
                    @curl_setopt($this->ch, CURLOPT_HEADERFUNCTION, null);
                    @curl_setopt($this->ch, CURLOPT_WRITEFUNCTION, null);
                }
                if ($this->mh && $this->ch) {
                    @curl_multi_remove_handle($this->mh, $this->ch);
                }
                if (PHP_VERSION_ID < 80500) {
                    if ($this->ch) {
                        @curl_close($this->ch);
                    }
                    if ($this->mh) {
                        @curl_multi_close($this->mh);
                    }
                }
                $this->ch = null;
                $this->mh = null;
            }

            public function __destruct()
            {
                $this->close();
            }
        };

        $readTimeout = (float) ($options['read_timeout'] ?? config('claude-mirror.http.read_timeout', 180));
        $streamTimeout = (float) ($options['stream_timeout'] ?? config('claude-mirror.http.stream_timeout', 3600));
        $connectTimeout = (float) ($options['connect_timeout'] ?? config('claude-mirror.http.connect_timeout', 15));
        $verify = (bool) ($options['verify_ssl'] ?? config('claude-mirror.http.verify_ssl', true));

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, max(1, (int) ceil($connectTimeout)));
        // CURLOPT_TIMEOUT caps the whole transfer, so it cannot stand in for
        // an idle timeout. Spending read_timeout that way cut a reply that was
        // still arriving normally, and curl reports no error when it does -
        // the caller just saw the stream end, and passed that on as a complete
        // reply. read_timeout is enforced as a real idle timeout below.
        curl_setopt($ch, CURLOPT_TIMEOUT, $streamTimeout <= 0 ? 0 : max(1, (int) ceil($streamTimeout)));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);

        if (str_starts_with(strtolower($url), 'https://') && defined('CURL_HTTP_VERSION_2TLS')) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2TLS);
        }

        $curlHeaders = [];
        $hasExpect = false;
        if (!empty($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                $cleanName = trim(str_replace(["\r", "\n"], '', (string) $name));
                if ($cleanName === '') {
                    continue;
                }
                if (strtolower($cleanName) === 'expect') {
                    $hasExpect = true;
                }
                $valStr = is_array($value) ? implode(', ', $value) : (string) $value;
                $curlHeaders[] = $cleanName . ': ' . str_replace(["\r", "\n"], '', $valStr);
            }
        }
        if (!$hasExpect) {
            $curlHeaders[] = 'Expect:';
        }
        if ($curlHeaders !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        }

        if (isset($options['body']) && is_string($options['body']) && $options['body'] !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['body']);
        }

        $proxy = $options['proxy'] ?? config('claude-mirror.http.proxy');
        if (is_string($proxy) && trim($proxy) !== '') {
            curl_setopt($ch, CURLOPT_PROXY, trim($proxy));
        }

        $statusCode = 0;
        $headers = [];
        $headersDone = false;
        $isIntermediateResponse = false;
        $firstBodySeen = false;
        $bufferedChunks = [];
        /** @var ?callable(string): void $activeCallback */
        $activeCallback = null;
        $lastByteAt = microtime(true);

        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($handle, string $rawLine) use (&$statusCode, &$headers, &$headersDone, &$isIntermediateResponse): int {
            $len = strlen($rawLine);
            $trimmed = trim($rawLine);

            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})(.*)$#i', $trimmed, $m)) {
                $code = (int) $m[1];
                $reason = strtolower(trim($m[2]));
                $isIntermediateResponse = ($code >= 100 && $code < 200)
                    || ($code === 200 && str_contains($reason, 'connection established'));
                if (!$isIntermediateResponse) {
                    $statusCode = $code;
                    $headers = [];
                }
                return $len;
            }

            if ($trimmed === '') {
                if (!$isIntermediateResponse && $statusCode >= 200) {
                    $headersDone = true;
                }
                return $len;
            }

            if (!$isIntermediateResponse) {
                $colon = strpos($rawLine, ':');
                if ($colon !== false) {
                    $hName = trim(substr($rawLine, 0, $colon));
                    $hVal = trim(substr($rawLine, $colon + 1));
                    if ($hName !== '') {
                        $targetKey = $hName;
                        foreach (array_keys($headers) as $existingKey) {
                            if (strcasecmp((string) $existingKey, $hName) === 0) {
                                $targetKey = (string) $existingKey;
                                break;
                            }
                        }
                        $headers[$targetKey][] = $hVal;
                    }
                }
            }

            return $len;
        });

        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$firstBodySeen, &$bufferedChunks, &$activeCallback, &$lastByteAt): int {
            $firstBodySeen = true;
            $lastByteAt = microtime(true);
            if ($chunk !== '') {
                if ($activeCallback !== null) {
                    $activeCallback($chunk);
                } else {
                    $bufferedChunks[] = $chunk;
                }
            }
            return strlen($chunk);
        });

        curl_multi_add_handle($mh, $ch);

        $running = 0;
        $multiErrorCode = 0;
        do {
            $mrc = curl_multi_exec($mh, $running);
            while (($info = curl_multi_info_read($mh)) !== false) {
                if (isset($info['result']) && (int) $info['result'] !== CURLE_OK) {
                    $multiErrorCode = (int) $info['result'];
                }
            }
            if ($headersDone || $firstBodySeen || $running === 0) {
                break;
            }
            $selected = curl_multi_select($mh, 0.05);
            if ($selected === -1) {
                usleep(1000);
            }
        } while ($running > 0 && ($mrc === CURLM_OK || $mrc === CURLM_CALL_MULTI_PERFORM));

        $errno = curl_errno($ch) ?: $multiErrorCode;
        if ($statusCode === 0 && $errno !== 0) {
            $errMsg = curl_error($ch) ?: curl_strerror($errno);
            $cleanupGuard->close();
            throw new UpstreamRequestException('Upstream Guzzle transport error: ' . $errMsg, 502);
        }

        $idleLimit = max(1.0, $readTimeout);
        $streamDriver = static function (callable $onChunk) use ($mh, $ch, $cleanupGuard, &$bufferedChunks, &$activeCallback, &$running, &$lastByteAt, $idleLimit): void {
            try {
                if ($bufferedChunks !== []) {
                    foreach ($bufferedChunks as $chunk) {
                        if ($chunk !== '') {
                            $onChunk($chunk);
                        }
                    }
                    $bufferedChunks = [];
                }

                $activeCallback = $onChunk;
                $lastByteAt = microtime(true);
                $streamErrno = 0;
                while ($running > 0) {
                    $mrc = curl_multi_exec($mh, $running);
                    // The outcome of a multi transfer lives here, not on the
                    // easy handle, which is why nothing ever noticed a cut.
                    while (($info = curl_multi_info_read($mh)) !== false) {
                        if (isset($info['result']) && (int) $info['result'] !== CURLE_OK) {
                            $streamErrno = (int) $info['result'];
                        }
                    }
                    if ($mrc !== CURLM_OK && $mrc !== CURLM_CALL_MULTI_PERFORM) {
                        break;
                    }
                    if ($running > 0) {
                        // A real idle timeout. curl's own low-speed option
                        // measures an average, so a stream that dies after a
                        // burst of text looks healthy for a long time after.
                        // Raising here rather than returning quietly is what
                        // lets the caller tell a finished reply from a lost
                        // one - returning is what made this invisible.
                        if (microtime(true) - $lastByteAt > $idleLimit) {
                            throw new UpstreamRequestException(
                                'The upstream stream sent nothing for ' . (int) $idleLimit . ' seconds.',
                                504
                            );
                        }
                        $selected = curl_multi_select($mh, 0.2);
                        if ($selected === -1) {
                            usleep(1000);
                        }
                    }
                }

                // curl does set an error when it cuts a transfer short; this
                // loop simply never looked, so a reply that stopped half way
                // was handed on as a reply that had finished.
                $errno = curl_errno($ch) ?: $streamErrno;
                if ($errno !== 0) {
                    throw new UpstreamRequestException(
                        'Upstream stream ended early: ' . (curl_error($ch) ?: curl_strerror($errno)),
                        502
                    );
                }
            } finally {
                $activeCallback = null;
                $cleanupGuard->close();
            }
        };

        return new TransportResponse($statusCode ?: 502, $headers, null, $streamDriver);
    }
}
