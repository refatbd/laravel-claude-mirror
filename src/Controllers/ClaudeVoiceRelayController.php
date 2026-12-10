<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Controllers\Concerns\ResolvesClaudeProxyContext;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

class ClaudeVoiceRelayController
{
    use ResolvesClaudeProxyContext;

    public function __construct(
        protected SecurityService $security,
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeClient $claudeClient,
    ) {}

    public function authorize(Request $request): Response
    {
        $key = (string) config('claude-mirror.voice.relay_key', '');
        $path = (string) $request->headers->get('X-Claude-Voice-Path', '');

        abort_unless(strlen($key) >= 32 && hash_equals($key, (string) $request->headers->get('X-Claude-Voice-Key', '')), 404);
        abort_unless($this->security->isAllowedHost($request->getHost())
            && $request->headers->get('Origin') === $this->security->resolveOrigin($request), 403);
        abort_unless($path === '/api/ws/speech_to_text/voice_stream'
            || preg_match('#\A/api/ws/voice/webrtc/organizations/([a-f0-9-]{36})/chat_conversations/[a-f0-9-]{36}\z#i', $path, $matches) === 1, 404);

        $authorizationRequest = $request->duplicate(server: array_replace($request->server->all(), [
            'REQUEST_URI' => $path,
            'PATH_INFO' => $path,
        ]));
        $guard = ClaudeMirror::resolveProxyRequestGuard();
        abort_if($guard !== null && $guard($authorizationRequest) === false, 404);
        $ctx = $this->resolveClaudeProxyContext($authorizationRequest, $matches[1] ?? null);
        try {
            if ($ctx['short_circuit'] instanceof Response) {
                return $ctx['short_circuit'];
            }
            $token = $ctx['token'];
            abort_unless($token !== null && $token->session_key, 503);
            abort_unless(($ctx['upstream_url'] ?? 'https://claude.ai') === 'https://claude.ai'
                && rtrim((string) config('claude-mirror.upstream'), '/') === 'https://claude.ai', 403);

            return response('', 204, [
                'X-Claude-Voice-Cookie' => $this->claudeClient->buildUpstreamCookieHeader($token, $matches[1] ?? null),
                'Cache-Control' => 'no-store',
            ]);
        } finally {
            $this->releaseClaudeProxyContext($ctx, true);
        }
    }
}
