<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Controllers\Concerns\ResolvesClaudeProxyContext;
use Refatbd\LaravelClaudeMirror\Services\ClaudeBrowserPatchManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeStreamObserver;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\ClaudeUrlRewriter;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proxies Claude.ai /api/* and /edge-api/* requests including unbuffered SSE streaming,
 * org_id-scoped account affinity, and SaaS request/stream/response hooks.
 */
class ClaudeApiProxyController extends Controller
{
    use ResolvesClaudeProxyContext;

    public function __construct(
        protected ClaudeTransportInterface $transport,
        protected ClaudeBrowserPatchManager $patcher,
        protected ClaudeUrlRewriter $rewriter,
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeClient $claudeClient,
        protected SecurityService $security,
        protected FailureTracker $failures
    ) {}

    public function proxyApi(Request $request, string $path = ''): Response
    {
        $prefix = '/' . trim((string) config('claude-mirror.routes.api_prefix', 'api'), '/');
        return $this->dispatch($request, $prefix, '/api/' . ltrim($path, '/'));
    }

    public function proxyEdgeApi(Request $request, string $path = ''): Response
    {
        $prefix = '/' . trim((string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'), '/');
        return $this->dispatch($request, $prefix, '/edge-api/' . ltrim($path, '/'));
    }

    public function proxyV1(Request $request, string $path = ''): Response
    {
        return $this->dispatch($request, '/v1', '/v1/' . ltrim($path, '/'));
    }

    public function proxyClaudeRpc(Request $request, string $path = ''): Response
    {
        return $this->dispatch($request, '/claudeai-rpc', '/claudeai-rpc/' . ltrim($path, '/'));
    }

    protected function dispatch(Request $request, string $localPrefix, string $upstreamPath): Response
    {
        $guard = ClaudeMirror::resolveProxyRequestGuard();
        if ($guard !== null && $guard($request) === false) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response()->json(['error' => 'Untrusted host header'], 421);
        }

        if ($this->isNoopTelemetryPath($upstreamPath)) {
            return response('', 204, ['Cache-Control' => 'no-store']);
        }

        $orgId = null;
        $conversationId = null;
        if (preg_match('#^/api/organizations/([A-Za-z0-9_-]+)(?:/chat_conversations/([A-Za-z0-9_-]+))?#', $upstreamPath, $m)) {
            $reservedSubpaths = ['discoverable', 'invites', 'create', 'pending_invites', 'billing', 'accept_invite'];
            if (!in_array(strtolower($m[1]), $reservedSubpaths, true)) {
                $orgId = $m[1];
                $conversationId = $m[2] ?? null;
            }
        } elseif (preg_match('#^/api/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/files/#i', $upstreamPath, $m)) {
            $orgId = $m[1];
        }

        $ctx = $this->resolveClaudeProxyContext($request, $orgId, false);
        if ($ctx['short_circuit'] instanceof Response) {
            return $ctx['short_circuit'];
        }

        if (empty($ctx['token']) && empty($ctx['skip_token_pool'])) {
            if (($ctx['meta']['pool_status'] ?? null) === 'busy') {
                $poolHeader = (string) config('claude-mirror.saas.pool_status_header', 'X-UniGPT-Pool-Status');
                $poolCode = (string) config('claude-mirror.saas.pool_busy_code', 'unigpt_pool_busy');
                return response()->json([
                    'error' => 'This workspace is busy. Please try again in a moment.',
                    'code' => $poolCode,
                ], 503, ['Retry-After' => '1', $poolHeader => 'busy', 'Cache-Control' => 'no-store']);
            }
            $this->failures->record('no_healthy_token', null, 'no_healthy_token', 'No active Claude sessionKey available');
            return response()->json(['error' => 'No active Claude sessionKey configured.'], 503);
        }

        $interceptor = ClaudeMirror::resolveBackendRequestInterceptor();
        if ($interceptor !== null) {
            $intercepted = $interceptor($request, $upstreamPath, $ctx);
            if ($intercepted instanceof Response) {
                $this->releaseClaudeProxyContext($ctx, true, $intercepted->getStatusCode());
                return $intercepted;
            }
        }

        $upstreamOrigin = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $targetUrl = $this->resolveUpstreamTargetUrl($upstreamOrigin, $upstreamPath, $request, $ctx);
        $headers = $this->buildUpstreamHeaders($request, $ctx, $upstreamOrigin, $upstreamPath, $orgId);
        $body = $this->resolveRequestBodyAndHeaders($request, $headers);
        $isCompletionStream = str_ends_with($upstreamPath, '/completion')
            || str_contains(strtolower((string) $request->headers->get('Accept', '')), 'text/event-stream');

        try {
            $upstream = $this->transport->send($request->method(), $targetUrl, [
                'headers' => $headers,
                'body' => $body,
                'proxy' => $this->resolveUpstreamProxy($ctx),
                'stream' => $isCompletionStream,
            ]);
        } catch (\Throwable $e) {
            $safeErr = $this->rewriter->scrubSecrets($e->getMessage());
            $this->failures->record('upstream_transport_error', null, 'transport_error', $safeErr);
            $this->notifyStreamObserver('failed', ['conversation_id' => $conversationId, 'error' => $safeErr], $request, $upstreamPath, $ctx);
            $this->releaseClaudeProxyContext($ctx, false, 502, $safeErr);
            return response()->json(['error' => 'Upstream Claude connection failed'], 502);
        }

        $status = $upstream->statusCode();
        if ($status < 400 && $status !== 302 && ($ctx['token'] ?? null) instanceof \Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken) {
            $this->claudeClient->captureEdgeCookiesFromHeaders($ctx['token'], $upstream->headers());
        }
        $contentType = $upstream->headerLine('Content-Type') ?: 'application/json';

        if ($status < 300 && stripos($contentType, 'text/event-stream') !== false) {
            return $this->streamResponse($upstream, $request, $upstreamPath, $conversationId, $ctx);
        }

        if ($status === 304) {
            $this->releaseClaudeProxyContext($ctx, true, 304);
            $cleaned = $this->patcher->cleanHeaders($upstream->headers(), false);
            $flatHeaders = [];
            foreach ($cleaned as $k => $v) {
                $flatHeaders[$k] = is_array($v) ? implode(', ', $v) : (string) $v;
            }
            return $this->attachAffinityCookieIfStandalone(response('', 304, $flatHeaders), $request, $ctx);
        }

        $rawBody = $upstream->body();
        $localOrigin = $this->security->resolveOrigin($request);
        $basePath = (string) ($ctx['base_path'] ?? '');
        $location = trim($upstream->headerLine('Location'));
        $isRedirect = $status >= 300 && $status < 400;
        $isAuthOrChallengeRedirect = $isRedirect && (
            $location === ''
            || preg_match('#(login|oauth|challenges\.cloudflare\.com|cdn-cgi/l/chk)#i', $location) === 1
        );

        $isUpstreamAuthOrRateOrServerError = $isAuthOrChallengeRedirect
            || in_array($status, [401, 403, 429], true)
            || $status >= 500;

        if ($isUpstreamAuthOrRateOrServerError) {
            $category = $status === 401
                ? 'upstream_unauthorized'
                : ($status === 429
                    ? 'upstream_rate_limited'
                    : ($status === 403 || $isAuthOrChallengeRedirect ? 'upstream_cf_or_auth_blocked' : 'upstream_http_' . $status));
            $diagSummary = $rawBody !== ''
                ? $rawBody
                : ($isRedirect
                    ? ($location !== '' ? 'Redirect to ' . $location : 'Empty redirect response')
                    : 'Empty HTTP ' . $status . ' response');
            $this->failures->record('upstream_http_' . $status, null, $category, $diagSummary);
            $this->releaseClaudeProxyContext($ctx, false, $status, 'Upstream returned HTTP ' . $status);

            $safeBody = $this->rewriter->scrubSecrets($rawBody);
            if ($isAuthOrChallengeRedirect || stripos($contentType, 'text/html') !== false || (stripos($contentType, 'json') === false && $safeBody === '')) {
                return response()->json([
                    'error' => 'Upstream Claude request blocked or challenged (HTTP ' . $status . ').',
                    'code' => $category,
                ], $isAuthOrChallengeRedirect ? 502 : $status);
            }

            return response($safeBody, $status, ['Content-Type' => $contentType, 'Cache-Control' => 'no-store']);
        }

        if ($status >= 400) {
            $this->releaseClaudeProxyContext($ctx, true, $status);
            $safeBody = $this->rewriter->scrubSecrets($rawBody);
            return response($safeBody, $status, ['Content-Type' => $contentType, 'Cache-Control' => 'no-store']);
        }

        if ($isRedirect) {
            $this->releaseClaudeProxyContext($ctx, true, $status);
            $cleaned = $this->patcher->cleanHeaders($upstream->headers(), false);
            $flatHeaders = [];
            foreach ($cleaned as $k => $v) {
                $flatHeaders[$k] = is_array($v) ? implode(', ', $v) : (string) $v;
            }
            $rewrittenLocation = $this->rewriter->rewriteText($location, $localOrigin, 'text/plain', $basePath);
            unset($flatHeaders['location']);
            $flatHeaders['Location'] = $rewrittenLocation;
            $flatHeaders['Cache-Control'] = 'no-store';
            return $this->attachAffinityCookieIfStandalone(response('', $status, $flatHeaders), $request, $ctx);
        }

        $this->releaseClaudeProxyContext($ctx, true, $status);

        $cleaned = $this->patcher->cleanHeaders($upstream->headers(), false);
        $flatHeaders = [];
        foreach ($cleaned as $k => $v) {
            $flatHeaders[$k] = is_array($v) ? implode(', ', $v) : (string) $v;
        }
        $flatHeaders['Cache-Control'] = 'no-store';

        $outBody = $rawBody;
        if (stripos($contentType, 'json') !== false || stripos($contentType, 'javascript') !== false || stripos($contentType, 'text/') !== false) {
            $outBody = $this->rewriter->rewriteText($rawBody, $localOrigin, $contentType, $basePath);
        }

        if ($status === 200 && $this->isIdentityBootstrapPath($upstreamPath)) {
            $decoded = json_decode($outBody, true);
            if (is_array($decoded)) {
                $customizer = ClaudeMirror::resolveBrowserSessionCustomizer();
                if ($customizer !== null) {
                    $customized = $customizer($decoded, $request, $ctx['token'] ?? null, $ctx);
                    if (is_array($customized)) {
                        $outBody = (string) json_encode($customized, JSON_UNESCAPED_SLASHES);
                    }
                }
            }
        }

        $response = response($outBody, $status, $flatHeaders);
        $filter = ClaudeMirror::resolveBackendResponseFilter();
        if ($filter !== null) {
            $filtered = $filter($response, $request, $upstreamPath, $ctx);
            if ($filtered instanceof Response) {
                $response = $filtered;
            }
        }

        return $this->attachAffinityCookieIfStandalone($response, $request, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     */
    protected function streamResponse(
        \Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse $upstream,
        Request $request,
        string $upstreamPath,
        ?string $conversationId,
        array $ctx
    ): Response {
        $observer = new ClaudeStreamObserver($conversationId);
        $this->notifyStreamObserver('started', ['conversation_id' => $conversationId], $request, $upstreamPath, $ctx);

        $response = response()->stream(function () use ($upstream, $observer, $request, $upstreamPath, $ctx): void {
            $hadError = false;
            $errMsg = null;

            try {
                $upstream->readStreamChunks(function (string $chunk) use ($observer, $request, $upstreamPath, $ctx): void {
                    $safeChunk = $this->rewriter->scrubSecrets($chunk);
                    $beforeEvents = $observer->eventCount();
                    $observer->feed($safeChunk);
                    if ($observer->eventCount() > $beforeEvents) {
                        $this->notifyStreamObserver('delta', $observer->telemetry(), $request, $upstreamPath, $ctx);
                    }
                    echo $safeChunk;
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                });
            } catch (\Throwable $e) {
                $hadError = true;
                $errMsg = $this->rewriter->scrubSecrets($e->getMessage());
            } finally {
                $result = $observer->finish($hadError, $errMsg);
                $this->notifyStreamObserver($result['event'], $result['telemetry'], $request, $upstreamPath, $ctx);
                $this->releaseClaudeProxyContext($ctx, $result['event'] === 'completed', $result['event'] === 'completed' ? 200 : 502, $errMsg);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);

        return $this->attachAffinityCookieIfStandalone($response, $request, $ctx);
    }

    /**
     * @param array<string, mixed> $telemetry
     * @param array<string, mixed> $ctx
     */
    protected function notifyStreamObserver(string $event, array $telemetry, Request $request, string $path, array $ctx): void
    {
        $observer = ClaudeMirror::resolveBackendStreamObserver();
        if ($observer !== null) {
            $observer($event, $telemetry, $request, $path, $ctx);
        }
    }

    protected function isIdentityBootstrapPath(string $path): bool
    {
        $clean = '/' . ltrim($path, '/');
        return str_starts_with($clean, '/api/bootstrap')
            || str_starts_with($clean, '/edge-api/bootstrap')
            || str_starts_with($clean, '/api/account');
    }

    /**
     * @param array<string, string> $headers
     */
    protected function resolveRequestBodyAndHeaders(Request $request, array &$headers): ?string
    {
        if (in_array($request->method(), ['GET', 'HEAD'], true)) {
            return null;
        }

        $raw = (string) $request->getContent();
        if ($raw !== '') {
            return $raw;
        }

        $files = $request->allFiles();
        $fields = $request->request->all();
        $isMultipartHeader = stripos((string) $request->headers->get('Content-Type', ''), 'multipart/form-data') !== false;

        if ($files === [] && (!$isMultipartHeader || $fields === [])) {
            return $raw;
        }

        $elements = [];
        $appendField = static function (string $name, mixed $value) use (&$appendField, &$elements): void {
            if (is_array($value)) {
                foreach ($value as $k => $sub) {
                    $appendField($name . '[' . $k . ']', $sub);
                }
                return;
            }
            if ($value instanceof UploadedFile) {
                return;
            }
            $elements[] = [
                'name' => $name,
                'contents' => (string) $value,
            ];
        };

        foreach ($fields as $key => $value) {
            $appendField((string) $key, $value);
        }

        $appendFile = static function (string $name, mixed $file) use (&$appendFile, &$elements): void {
            if (is_array($file)) {
                foreach ($file as $k => $sub) {
                    $appendFile($name . '[' . $k . ']', $sub);
                }
                return;
            }
            if (!$file instanceof UploadedFile) {
                return;
            }
            $realPath = $file->getRealPath();
            $contents = ($realPath !== false && is_file($realPath)) ? @file_get_contents($realPath) : false;
            if ($contents === false) {
                $contents = $file->getContent();
            }
            $elements[] = [
                'name' => $name,
                'contents' => $contents,
                'filename' => $file->getClientOriginalName() ?: 'upload.bin',
                'headers' => [
                    'Content-Type' => $file->getClientMimeType() ?: 'application/octet-stream',
                ],
            ];
        };

        foreach ($files as $key => $file) {
            $appendFile((string) $key, $file);
        }

        if ($elements === []) {
            return $raw;
        }

        $multipart = new MultipartStream($elements);
        foreach (array_keys($headers) as $headerName) {
            if (strtolower($headerName) === 'content-type') {
                unset($headers[$headerName]);
            }
        }
        $headers['Content-Type'] = 'multipart/form-data; boundary=' . $multipart->getBoundary();

        return (string) $multipart;
    }

    protected function isNoopTelemetryPath(string $upstreamPath): bool
    {
        if (!config('claude-mirror.browser.block_telemetry', true)) {
            return false;
        }

        $paths = config('claude-mirror.browser.noop_telemetry_paths', []);
        if (!is_array($paths) || $paths === []) {
            return false;
        }

        foreach ($paths as $prefix) {
            $clean = trim((string) $prefix);
            if ($clean === '') {
                continue;
            }
            if ($upstreamPath === $clean) {
                return true;
            }
            if (str_ends_with($clean, '/') && str_starts_with($upstreamPath, $clean)) {
                return true;
            }
            if (!str_ends_with($clean, '/') && str_starts_with($upstreamPath, $clean . '/')) {
                return true;
            }
        }

        return false;
    }
}
