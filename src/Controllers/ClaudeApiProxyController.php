<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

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

    protected function dispatch(Request $request, string $localPrefix, string $upstreamPath): Response
    {
        $guard = ClaudeMirror::resolveProxyRequestGuard();
        if ($guard !== null && $guard($request) === false) {
            abort(404);
        }

        if (!$this->security->isAllowedHost($request->getHost())) {
            return response()->json(['error' => 'Untrusted host header'], 421);
        }

        $orgId = null;
        $conversationId = null;
        if (preg_match('#^/api/organizations/([A-Za-z0-9_-]+)(?:/chat_conversations/([A-Za-z0-9_-]+))?#', $upstreamPath, $m)) {
            $orgId = $m[1];
            $conversationId = $m[2] ?? null;
        }

        $ctx = $this->resolveClaudeProxyContext($request, $orgId, false);
        if ($ctx['short_circuit'] instanceof Response) {
            return $ctx['short_circuit'];
        }

        if (empty($ctx['token']) && empty($ctx['skip_token_pool'])) {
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
        $body = in_array($request->method(), ['GET', 'HEAD'], true) ? null : (string) $request->getContent();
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
            $this->failures->record('upstream_transport_error', null, 'transport_error', $e->getMessage());
            $this->notifyStreamObserver('failed', ['conversation_id' => $conversationId, 'error' => $e->getMessage()], $request, $upstreamPath, $ctx);
            $this->releaseClaudeProxyContext($ctx, false, 502, $e->getMessage());
            return response()->json(['error' => 'Upstream Claude connection failed'], 502);
        }

        $status = $upstream->statusCode();
        $contentType = $upstream->headerLine('Content-Type') ?: 'application/json';

        if ($status < 400 && stripos($contentType, 'text/event-stream') !== false) {
            return $this->streamResponse($upstream, $request, $upstreamPath, $conversationId, $ctx);
        }

        $rawBody = $upstream->body();
        $localOrigin = $this->security->resolveOrigin($request);
        $basePath = (string) ($ctx['base_path'] ?? '');

        if ($status >= 400 || ($status === 302 && str_contains(strtolower($upstream->headerLine('Location')), 'login'))) {
            $category = $status === 401 ? 'upstream_unauthorized' : ($status === 429 ? 'upstream_rate_limited' : ($status === 403 || $status === 302 ? 'upstream_cf_or_auth_blocked' : 'upstream_http_' . $status));
            $this->failures->record('upstream_http_' . $status, null, $category, $rawBody);
            $this->releaseClaudeProxyContext($ctx, false, $status, 'Upstream returned HTTP ' . $status);

            $safeBody = $this->rewriter->scrubSecrets($rawBody);
            if (stripos($contentType, 'text/html') !== false) {
                return response()->json([
                    'error' => 'Upstream Claude request blocked or challenged (HTTP ' . $status . ').',
                    'code' => $category,
                ], $status === 302 ? 502 : $status);
            }

            return response($safeBody, $status, ['Content-Type' => $contentType, 'Cache-Control' => 'no-store']);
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
                $upstream->readStreamChunks(function (string $chunk) use ($observer): void {
                    $safeChunk = $this->rewriter->scrubSecrets($chunk);
                    $observer->feed($safeChunk);
                    echo $safeChunk;
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                });
            } catch (\Throwable $e) {
                $hadError = true;
                $errMsg = $e->getMessage();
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
}
