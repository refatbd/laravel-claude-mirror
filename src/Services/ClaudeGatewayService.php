<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Exceptions\UpstreamRequestException;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorConversation;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Translates Anthropic Messages (/v1/messages) and OpenAI Chat Completions (/v1/chat/completions)
 * calls into authenticated Claude.ai web conversations + completions with multi-account failover
 * and zero-buffer SSE streaming.
 */
class ClaudeGatewayService
{
    public const ROOT_PARENT_UUID = '00000000-0000-4000-8000-000000000000';

    public function __construct(
        protected ClaudeTokenPoolManager $pool,
        protected ?ClaudeTransportInterface $transport = null,
        protected ?ClaudeClient $client = null,
        protected ?ClaudeModelCatalog $catalog = null,
        protected ?FailureTracker $failures = null,
        protected ?SecurityService $security = null,
        protected ?ClaudeUrlRewriter $rewriter = null
    ) {
        $this->failures ??= app()->bound(FailureTracker::class) ? app(FailureTracker::class) : new FailureTracker();
        $this->security ??= app()->bound(SecurityService::class) ? app(SecurityService::class) : new SecurityService();
        $this->rewriter ??= app()->bound(ClaudeUrlRewriter::class) ? app(ClaudeUrlRewriter::class) : new ClaudeUrlRewriter();
    }

    protected function transport(): ClaudeTransportInterface
    {
        return $this->transport ?? app(ClaudeTransportInterface::class);
    }

    protected function client(): ClaudeClient
    {
        return $this->client ?? app(ClaudeClient::class);
    }

    protected function catalog(): ClaudeModelCatalog
    {
        return $this->catalog ?? app(ClaudeModelCatalog::class);
    }

    public function handleMessages(Request $request): Response
    {
        return $this->dispatch($request, 'anthropic');
    }

    public function handleChatCompletions(Request $request): Response
    {
        return $this->dispatch($request, 'openai');
    }

    protected function dispatch(Request $request, string $protocol): Response
    {
        $payload = $request->json()->all();
        if (!is_array($payload) || $payload === []) {
            $decoded = json_decode((string) $request->getContent(), true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        $spec = $this->normalizeRequest($payload, $request, $protocol);
        if (isset($spec['error'])) {
            return $this->errorResponse($protocol, 400, (string) $spec['error']);
        }

        $attempts = 0;
        $maxAttempts = max(1, min(3, (int) $this->pool->getPoolStats()['active']));
        $lastError = null;
        $lastStatus = 502;

        while ($attempts < $maxAttempts) {
            $attempts++;
            $conversation = $this->resolveExistingConversation($spec);
            $preferredTokenId = $conversation?->token_id ? (string) $conversation->token_id : null;
            $preferredOrgId = $conversation?->org_id ?: null;

            $token = $this->pool->acquire($preferredTokenId, $preferredOrgId);
            if (!$token) {
                if ($attempts > 1 && $lastError !== null) {
                    return $this->errorResponse($protocol, $lastStatus, $lastError);
                }
                $this->failures->record('no_healthy_token', null, 'no_healthy_token', 'No active Claude sessionKey available for /v1 gateway');
                return $this->errorResponse($protocol, 503, 'No active Claude session account available in pool.');
            }

            try {
                $orgId = $this->ensureTokenOrgId($token);
                [$convState, $upstream] = $this->executeCompletionWithClearanceHealing($token, $orgId, $spec, $conversation);

                $status = $upstream->statusCode();
                if ($status < 400 && $status !== 302) {
                    $this->client()->captureEdgeCookiesFromHeaders($token, $upstream->headers());
                }
                $contentType = $upstream->headerLine('Content-Type');
                $isSse = stripos($contentType, 'text/event-stream') !== false;

                if ($status >= 400 || $status === 302) {
                    $safeMsg = $this->formatUpstreamErrorMessage($status, $upstream->body());
                    $isTransientAuth = in_array($status, [302, 401, 403, 429], true);
                    $penalizeToken = $isTransientAuth || $status >= 500;
                    $this->pool->release($token, !$penalizeToken, $penalizeToken ? $status : null, $penalizeToken ? $safeMsg : null);
                    $this->failures->record('gateway_upstream_' . $status, null, $status === 429 ? 'upstream_rate_limited' : ($isTransientAuth ? 'upstream_cf_or_auth_blocked' : 'upstream_http_' . $status), $safeMsg);
                    $lastStatus = $status === 302 ? 502 : $status;
                    $lastError = $safeMsg;
                    if ($isTransientAuth && $attempts < $maxAttempts) {
                        continue;
                    }
                    return $this->errorResponse($protocol, $lastStatus, $lastError);
                }

                if ($spec['stream'] && $isSse) {
                    return $this->buildStreamingResponse($upstream, $token, $orgId, $convState, $spec, $request, $protocol);
                }

                $collected = $this->consumeUpstreamToSummary($upstream, $isSse);
                $this->pool->release($token, $collected['error'] === null, $collected['error'] === null ? 200 : 502, $collected['error']);
                if ($collected['error'] !== null) {
                    $this->failures->record('gateway_stream_error', null, 'stream_parse_error', $collected['error']);
                    return $this->errorResponse($protocol, 502, $collected['error']);
                }

                $localConvId = $this->finalizeConversationState($token, $orgId, $convState, $spec, $collected);
                $body = $protocol === 'anthropic'
                    ? $this->formatAnthropicJson($collected, $spec['model'])
                    : $this->formatOpenAiJson($collected, $spec['model']);

                $headers = ['Cache-Control' => 'no-store'];
                if ($localConvId !== null) {
                    $headers['X-Mirror-Conversation-Id'] = $localConvId;
                }

                return response()->json($body, 200, $headers);
            } catch (\Throwable $e) {
                $code = ($e instanceof UpstreamRequestException && $e->getCode() > 0) ? $e->getCode() : 502;
                $safeErr = $this->formatUpstreamErrorMessage($code, $e->getMessage());
                $isTransientAuth = in_array($code, [302, 401, 403, 429], true);
                $penalizeToken = $isTransientAuth || $code >= 500;
                $this->pool->release($token, !$penalizeToken, $penalizeToken ? $code : null, $penalizeToken ? $safeErr : null);
                $this->failures->record('gateway_exception', null, $this->failures->classifyProtocolFailure($e), $safeErr);
                $lastError = $safeErr;
                $lastStatus = $code >= 400 && $code < 600 ? $code : 502;
                if ($isTransientAuth && $attempts < $maxAttempts) {
                    continue;
                }
                return $this->errorResponse($protocol, $lastStatus, $lastError ?: 'Upstream Claude gateway failure.');
            }
        }

        return $this->errorResponse($protocol, $lastStatus, $lastError ?: 'Upstream Claude gateway failure.');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function normalizeRequest(array $payload, Request $request, string $protocol): array
    {
        $rawMessages = $payload['messages'] ?? null;
        if (!is_array($rawMessages) || $rawMessages === []) {
            return ['error' => 'The `messages` array is required and must contain at least one message.'];
        }

        $systemParts = [];
        if (isset($payload['system'])) {
            $sysText = $this->extractTextFromContent($payload['system']);
            if ($sysText !== '') {
                $systemParts[] = $sysText;
            }
        }

        $normalizedMessages = [];
        $latestMedia = [];
        $latestAttachments = [];

        foreach ($rawMessages as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $role = strtolower(trim((string) ($msg['role'] ?? 'user')));
            $rawContent = $msg['content'] ?? '';
            $text = $this->extractTextFromContent($rawContent);

            if (in_array($role, ['system', 'developer'], true)) {
                if ($text !== '') {
                    $systemParts[] = $text;
                }
                continue;
            }

            if ($role === 'tool') {
                $toolName = (string) ($msg['name'] ?? $msg['tool_call_id'] ?? 'tool');
                $text = "[Tool Result ({$toolName})]: " . $text;
                $role = 'user';
            }

            $normalizedMessages[] = [
                'role' => $role === 'assistant' ? 'assistant' : 'user',
                'content' => $text,
                'media' => $this->extractMediaParts($rawContent),
            ];
        }

        if ($normalizedMessages === []) {
            return ['error' => 'At least one user or assistant message is required.'];
        }

        $lastIdx = count($normalizedMessages) - 1;
        $latestMedia = $normalizedMessages[$lastIdx]['media'];

        if (is_array($payload['attachments'] ?? null)) {
            foreach ($payload['attachments'] as $att) {
                if (!is_array($att)) {
                    continue;
                }
                if (!empty($att['extracted_content'])) {
                    $content = (string) $att['extracted_content'];
                    $latestAttachments[] = [
                        'file_name' => (string) ($att['file_name'] ?? 'attachment.txt'),
                        'file_type' => (string) ($att['file_type'] ?? 'text/plain'),
                        'file_size' => (int) ($att['file_size'] ?? strlen($content)),
                        'extracted_content' => $content,
                    ];
                }
            }
        }

        $convId = trim((string) ($payload['conversation_id'] ?? $request->headers->get('X-Mirror-Conversation-Id', '')));
        $oneShot = filter_var($payload['one_shot'] ?? $payload['private'] ?? false, FILTER_VALIDATE_BOOL);

        return [
            'model' => $this->catalog()->resolveModel(isset($payload['model']) ? (string) $payload['model'] : null),
            'stream' => filter_var($payload['stream'] ?? false, FILTER_VALIDATE_BOOL),
            'system' => implode("\n\n", array_filter($systemParts)),
            'messages' => $normalizedMessages,
            'media' => $latestMedia,
            'attachments' => $latestAttachments,
            'files' => array_values(array_filter(array_map('strval', is_array($payload['files'] ?? null) ? $payload['files'] : []))),
            'thinking' => is_array($payload['thinking'] ?? null) ? (string) ($payload['thinking']['type'] ?? 'enabled') : null,
            'conversation_id' => $convId !== '' ? $convId : null,
            'one_shot' => $oneShot,
            'protocol' => $protocol,
            'client_headers' => $this->extractSafeClientHeaders($request),
        ];
    }

    /**
     * Captures browser TLS/client hints from Playground/browser requests without passing client SDK
     * user-agents (like python/guzzle) that make Cloudflare challenges stricter.
     *
     * @return array<string, string>
     */
    protected function extractSafeClientHeaders(Request $request): array
    {
        $headers = [];
        $lang = trim(str_replace(["\r", "\n"], '', (string) $request->headers->get('Accept-Language', '')));
        if ($lang !== '') {
            $headers['Accept-Language'] = $lang;
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    protected function buildGatewayHeaders(ClaudeMirrorToken $token, array $spec, string $refererPath, array $extra = []): array
    {
        $clientHeaders = is_array($spec['client_headers'] ?? null) ? $spec['client_headers'] : [];
        if ($token->user_agent) {
            unset($clientHeaders['User-Agent']);
        }

        return $this->client()->buildCommonHeaders($token, $refererPath, array_merge($clientHeaders, $extra));
    }

    protected function extractTextFromContent(mixed $content): string
    {
        if (is_string($content)) {
            return $content;
        }

        if (!is_array($content)) {
            return '';
        }

        $parts = [];
        foreach ($content as $block) {
            if (is_string($block)) {
                $parts[] = $block;
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if (($type === 'text' || $type === 'input_text') && is_string($block['text'] ?? null)) {
                $parts[] = $block['text'];
            } elseif ($type === 'tool_result') {
                $parts[] = $this->extractTextFromContent($block['content'] ?? '');
            } elseif ($type === 'document' && is_string($block['source']['data'] ?? null)) {
                $parts[] = (string) $block['source']['data'];
            }
        }

        return implode("\n", array_filter($parts, static fn (string $s): bool => $s !== ''));
    }

    /**
     * @return array<int, array{mime: string, data: string, filename: string}>
     */
    protected function extractMediaParts(mixed $content): array
    {
        if (!is_array($content)) {
            return [];
        }

        $media = [];
        $idx = 0;
        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = (string) ($block['type'] ?? '');
            if ($type === 'image' && is_array($block['source'] ?? null) && ($block['source']['type'] ?? '') === 'base64') {
                $raw = base64_decode((string) ($block['source']['data'] ?? ''), true);
                if ($raw !== false && $raw !== '') {
                    $mime = (string) ($block['source']['media_type'] ?? 'image/png');
                    $ext = explode('/', $mime)[1] ?? 'png';
                    $media[] = ['mime' => $mime, 'data' => $raw, 'filename' => 'image_' . (++$idx) . '.' . $ext];
                }
            } elseif ($type === 'image_url') {
                $url = (string) ($block['image_url']['url'] ?? (is_string($block['image_url'] ?? null) ? $block['image_url'] : ''));
                if (preg_match('#^data:([^;]+);base64,(.+)$#s', $url, $m)) {
                    $raw = base64_decode($m[2], true);
                    if ($raw !== false && $raw !== '') {
                        $ext = explode('/', $m[1])[1] ?? 'png';
                        $media[] = ['mime' => $m[1], 'data' => $raw, 'filename' => 'image_' . (++$idx) . '.' . $ext];
                    }
                }
            }
        }

        return $media;
    }

    /**
     * @param array<string, mixed> $spec
     */
    protected function resolveExistingConversation(array $spec): ?ClaudeMirrorConversation
    {
        if (!empty($spec['one_shot'])) {
            return null;
        }

        if (!empty($spec['conversation_id'])) {
            return ClaudeMirrorConversation::where('conversation_id', (string) $spec['conversation_id'])->first();
        }

        if (count($spec['messages']) > 1) {
            $prefix = array_slice($spec['messages'], 0, -1);
            $hash = $this->computeTranscriptHash($prefix);
            return ClaudeMirrorConversation::where('transcript_hash', $hash)
                ->orderByDesc('last_active_at')
                ->first();
        }

        return null;
    }

    protected function ensureTokenOrgId(ClaudeMirrorToken $token): string
    {
        if (is_string($token->org_id) && trim($token->org_id) !== '') {
            return trim($token->org_id);
        }

        $orgs = $this->client()->fetchOrganizations(
            (string) $token->session_key,
            $token->cf_clearance,
            $token->user_agent,
            $token->proxy_url
        );
        $preferred = $this->client()->selectPreferredOrganization($orgs);
        $orgId = (string) ($preferred['uuid'] ?? '');
        if ($orgId === '') {
            throw new UpstreamRequestException('Claude account has no valid organization UUID.', 502);
        }

        $meta = is_array($token->account_meta) ? $token->account_meta : [];
        $meta['organizations'] = $orgs;
        $token->org_id = $orgId;
        $token->plan_type = $preferred ? $this->client()->inferPlanType($preferred) : $token->plan_type;
        $token->account_meta = $meta;
        $token->save();

        return $orgId;
    }

    /**
     * Executes conversation preparation + completion and automatically self-heals expired
     * stored cf_clearance / cached edge cookies once when a direct HTTP 403 challenge clears without them.
     *
     * @param array<string, mixed> $spec
     * @return array{0: array<string, mixed>, 1: \Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse}
     */
    protected function executeCompletionWithClearanceHealing(
        ClaudeMirrorToken $token,
        string $orgId,
        array $spec,
        ?ClaudeMirrorConversation $conversation
    ): array {
        $convState = null;
        $initialException = null;
        $upstream = null;

        try {
            $convState = $this->prepareUpstreamConversation($token, $orgId, $spec, $conversation);
            $upstream = $this->sendCompletionRequest($token, $orgId, $convState, $spec);
            if ($upstream->statusCode() !== 403) {
                return [$convState, $upstream];
            }
        } catch (UpstreamRequestException $e) {
            if ($e->getCode() !== 403) {
                throw $e;
            }
            $initialException = $e;
        }

        $originalCf = $token->cf_clearance;
        $hasStoredCf = is_string($originalCf) && trim($originalCf) !== '';
        $hasCachedEdge = $this->client()->hasCachedEdgeCookies($token);

        if (!$hasStoredCf && !$hasCachedEdge) {
            if ($initialException !== null) {
                throw $initialException;
            }
            /** @var \Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse $upstream */
            return [$convState, $upstream];
        }

        $this->client()->clearEdgeCookiesCache($token);
        if ($hasStoredCf) {
            $token->cf_clearance = null;
        }

        try {
            if ($convState === null) {
                $convState = $this->prepareUpstreamConversation($token, $orgId, $spec, $conversation);
            }
            $retryUpstream = $this->sendCompletionRequest($token, $orgId, $convState, $spec);

            if ($retryUpstream->statusCode() < 400 && $retryUpstream->statusCode() !== 302) {
                if ($hasStoredCf) {
                    $token->save();
                }
                return [$convState, $retryUpstream];
            }

            if ($hasStoredCf) {
                $token->cf_clearance = $originalCf;
            }
            return [$convState, $retryUpstream];
        } catch (\Throwable $retryError) {
            if ($hasStoredCf) {
                $token->cf_clearance = $originalCf;
            }
            throw $retryError;
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    protected function prepareUpstreamConversation(
        ClaudeMirrorToken $token,
        string $orgId,
        array $spec,
        ?ClaudeMirrorConversation $existing
    ): array {
        $uploadedFileIds = $spec['files'];
        foreach ($spec['media'] as $part) {
            $uuid = $this->uploadBinaryMedia($token, $orgId, $part['filename'], $part['mime'], $part['data']);
            if ($uuid !== null) {
                $uploadedFileIds[] = $uuid;
            }
        }

        $isContinuation = $existing !== null && !empty($existing->upstream_conversation_uuid);
        if ($isContinuation) {
            $lastMsg = $spec['messages'][count($spec['messages']) - 1];
            return [
                'is_new' => false,
                'local_conversation' => $existing,
                'upstream_uuid' => (string) $existing->upstream_conversation_uuid,
                'parent_message_uuid' => $existing->last_leaf_message_uuid ?: self::ROOT_PARENT_UUID,
                'prompt' => $lastMsg['content'],
                'attachments' => $spec['attachments'],
                'files' => $uploadedFileIds,
            ];
        }

        $upstreamUuid = (string) Str::uuid();
        $upstreamOrigin = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $proxy = $token->proxy_url ?: config('claude-mirror.http.proxy');

        $createRes = $this->transport()->send('POST', $upstreamOrigin . '/api/organizations/' . $orgId . '/chat_conversations', [
            'headers' => $this->buildGatewayHeaders($token, $spec, '/new', [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ]),
            'proxy' => $proxy,
            'body' => (string) json_encode([
                'uuid' => $upstreamUuid,
                'name' => '',
                'model' => $spec['model'],
                'include_conversation_preferences' => true,
                'is_temporary' => (bool) ($spec['one_shot'] ?? false),
            ], JSON_UNESCAPED_SLASHES),
        ]);

        if ($createRes->statusCode() < 400 && $createRes->statusCode() !== 302) {
            $this->client()->captureEdgeCookiesFromHeaders($token, $createRes->headers());
        }

        if ($createRes->statusCode() >= 400 || $createRes->statusCode() === 302) {
            throw UpstreamRequestException::fromStatus($createRes->statusCode(), $createRes->body() ?: 'Failed creating Claude conversation');
        }

        $decoded = json_decode($createRes->body(), true);
        if (is_array($decoded) && !empty($decoded['uuid']) && is_string($decoded['uuid'])) {
            $upstreamUuid = $decoded['uuid'];
        }

        return [
            'is_new' => true,
            'local_conversation' => $existing,
            'upstream_uuid' => $upstreamUuid,
            'parent_message_uuid' => self::ROOT_PARENT_UUID,
            'prompt' => $this->compileInitialPrompt($spec['system'], $spec['messages']),
            'attachments' => $spec['attachments'],
            'files' => $uploadedFileIds,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    protected function compileInitialPrompt(string $system, array $messages): string
    {
        if (count($messages) === 1 && $system === '') {
            return (string) $messages[0]['content'];
        }

        $chunks = [];
        if ($system !== '') {
            $chunks[] = "[System Instructions]\n" . $system;
        }

        if (count($messages) === 1) {
            $chunks[] = (string) $messages[0]['content'];
        } else {
            foreach ($messages as $m) {
                $label = $m['role'] === 'assistant' ? 'Assistant' : 'Human';
                $chunks[] = "{$label}: " . (string) $m['content'];
            }
        }

        return implode("\n\n", array_filter($chunks, static fn (string $c): bool => trim($c) !== ''));
    }

    /**
     * @param array<string, mixed> $convState
     * @param array<string, mixed> $spec
     */
    protected function sendCompletionRequest(ClaudeMirrorToken $token, string $orgId, array $convState, array $spec): \Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse
    {
        $upstreamOrigin = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $url = $upstreamOrigin . '/api/organizations/' . $orgId . '/chat_conversations/' . $convState['upstream_uuid'] . '/completion';

        $body = [
            'prompt' => $convState['prompt'],
            'parent_message_uuid' => $convState['parent_message_uuid'],
            'timezone' => 'UTC',
            'model' => $spec['model'],
            'personalized_styles' => [],
            'attachments' => $convState['attachments'],
            'files' => $convState['files'],
            'sync_sources' => [],
            'rendering_mode' => 'messages',
        ];
        if (!empty($spec['thinking'])) {
            $body['paprika_mode'] = $spec['thinking'] === 'enabled' ? 'extended' : 'auto';
        }

        return $this->transport()->send('POST', $url, [
            'headers' => $this->buildGatewayHeaders($token, $spec, '/chat/' . $convState['upstream_uuid'], [
                'Accept' => 'text/event-stream, application/json',
                'Content-Type' => 'application/json',
            ]),
            'proxy' => $token->proxy_url ?: config('claude-mirror.http.proxy'),
            'stream' => true,
            'body' => (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function uploadBinaryMedia(
        ClaudeMirrorToken $token,
        string $orgId,
        string $filename,
        string $mimeType,
        string $bytes
    ): ?string {
        $upstreamOrigin = rtrim((string) config('claude-mirror.upstream', 'https://claude.ai'), '/');
        $multipart = new MultipartStream([[
            'name' => 'file',
            'contents' => $bytes,
            'filename' => $filename,
            'headers' => ['Content-Type' => $mimeType],
        ]]);

        $res = $this->transport()->send('POST', $upstreamOrigin . '/api/' . $orgId . '/upload', [
            'headers' => $this->client()->buildCommonHeaders($token, '/new', [
                'Accept' => 'application/json',
                'Content-Type' => 'multipart/form-data; boundary=' . $multipart->getBoundary(),
            ]),
            'proxy' => $token->proxy_url ?: config('claude-mirror.http.proxy'),
            'body' => (string) $multipart,
        ]);

        if ($res->statusCode() < 400 && $res->statusCode() !== 302) {
            $this->client()->captureEdgeCookiesFromHeaders($token, $res->headers());
        }

        if ($res->statusCode() >= 200 && $res->statusCode() < 300) {
            $decoded = json_decode($res->body(), true);
            if (is_array($decoded) && !empty($decoded['file_uuid']) && is_string($decoded['file_uuid'])) {
                return $decoded['file_uuid'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $convState
     * @param array<string, mixed> $spec
     */
    protected function buildStreamingResponse(
        \Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse $upstream,
        ClaudeMirrorToken $token,
        string $orgId,
        array $convState,
        array $spec,
        Request $request,
        string $protocol
    ): Response {
        $msgId = $protocol === 'anthropic' ? ('msg_' . Str::random(24)) : ('chatcmpl-' . Str::random(24));
        $created = time();
        $localConvId = $convState['local_conversation']?->conversation_id ?? ('cm_' . Str::random(18));

        $headers = [
            'Content-Type' => 'text/event-stream; charset=utf-8',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ];
        if (empty($spec['one_shot'])) {
            $headers['X-Mirror-Conversation-Id'] = $localConvId;
        }

        return response()->stream(function () use ($upstream, $token, $orgId, $convState, $spec, $request, $protocol, $msgId, $created, $localConvId): void {
            $observer = new ClaudeStreamObserver($convState['upstream_uuid']);
            $this->notifyStreamObserver('started', ['conversation_id' => $convState['upstream_uuid']], $request, '/v1/' . ($protocol === 'anthropic' ? 'messages' : 'chat/completions'), $token);

            $text = '';
            $thinking = '';
            $leafUuid = null;
            $stopReason = null;
            $inputTokens = 0;
            $outputTokens = 0;
            $streamError = null;
            $buffer = '';
            $sentOpenHeader = false;
            $blockOpen = false;

            $emitSse = static function (string $line): void {
                echo $line;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            $ensureOpenHeader = static function () use (&$sentOpenHeader, &$blockOpen, $protocol, $msgId, $created, $spec, $emitSse): void {
                if ($sentOpenHeader) {
                    return;
                }
                $sentOpenHeader = true;
                if ($protocol === 'anthropic') {
                    $emitSse("event: message_start\ndata: " . json_encode([
                        'type' => 'message_start',
                        'message' => [
                            'id' => $msgId,
                            'type' => 'message',
                            'role' => 'assistant',
                            'model' => $spec['model'],
                            'content' => [],
                            'stop_reason' => null,
                            'stop_sequence' => null,
                            'usage' => ['input_tokens' => 0, 'output_tokens' => 0],
                        ],
                    ], JSON_UNESCAPED_SLASHES) . "\n\n");
                    $emitSse("event: content_block_start\ndata: " . json_encode([
                        'type' => 'content_block_start',
                        'index' => 0,
                        'content_block' => ['type' => 'text', 'text' => ''],
                    ], JSON_UNESCAPED_SLASHES) . "\n\n");
                    $blockOpen = true;
                } else {
                    $emitSse('data: ' . json_encode([
                        'id' => $msgId,
                        'object' => 'chat.completion.chunk',
                        'created' => $created,
                        'model' => $spec['model'],
                        'choices' => [['index' => 0, 'delta' => ['role' => 'assistant'], 'finish_reason' => null]],
                    ], JSON_UNESCAPED_SLASHES) . "\n\n");
                }
            };

            try {
                $upstream->readStreamChunks(function (string $chunk) use (
                    &$buffer,
                    &$text,
                    &$thinking,
                    &$leafUuid,
                    &$stopReason,
                    &$inputTokens,
                    &$outputTokens,
                    &$streamError,
                    $observer,
                    $ensureOpenHeader,
                    $protocol,
                    $msgId,
                    $created,
                    $spec,
                    $emitSse,
                    $request,
                    $token
                ): void {
                    $safe = $this->rewriter->scrubSecrets($chunk);
                    $observer->feed($safe);
                    $buffer .= str_replace(["\r\n", "\r"], "\n", $safe);

                    while (($pos = strpos($buffer, "\n\n")) !== false) {
                        $block = substr($buffer, 0, $pos);
                        $buffer = substr($buffer, $pos + 2);
                        $evt = $this->parseSseBlock($block);
                        if ($evt === null) {
                            continue;
                        }

                        if ($evt['leaf_uuid'] !== null) {
                            $leafUuid = $evt['leaf_uuid'];
                        }
                        if ($evt['input_tokens'] > 0) {
                            $inputTokens = max($inputTokens, $evt['input_tokens']);
                        }
                        if ($evt['output_tokens'] > 0) {
                            $outputTokens = max($outputTokens, $evt['output_tokens']);
                        }
                        if ($evt['stop_reason'] !== null) {
                            $stopReason = $evt['stop_reason'];
                        }
                        if ($evt['thinking_delta'] !== '') {
                            $thinking .= $evt['thinking_delta'];
                        }
                        if ($evt['error'] !== null) {
                            $streamError = $evt['error'];
                            continue;
                        }
                        if ($evt['text_delta'] !== '') {
                            $ensureOpenHeader();
                            $text .= $evt['text_delta'];
                            $this->notifyStreamObserver('delta', $observer->telemetry(), $request, '/v1/' . ($protocol === 'anthropic' ? 'messages' : 'chat/completions'), $token);

                            if ($protocol === 'anthropic') {
                                $emitSse("event: content_block_delta\ndata: " . json_encode([
                                    'type' => 'content_block_delta',
                                    'index' => 0,
                                    'delta' => ['type' => 'text_delta', 'text' => $evt['text_delta']],
                                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n");
                            } else {
                                $emitSse('data: ' . json_encode([
                                    'id' => $msgId,
                                    'object' => 'chat.completion.chunk',
                                    'created' => $created,
                                    'model' => $spec['model'],
                                    'choices' => [['index' => 0, 'delta' => ['content' => $evt['text_delta']], 'finish_reason' => null]],
                                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n");
                            }
                        }
                    }
                });

                if (trim($buffer) !== '') {
                    $evt = $this->parseSseBlock($buffer);
                    if ($evt !== null) {
                        if ($evt['text_delta'] !== '') {
                            $ensureOpenHeader();
                            $text .= $evt['text_delta'];
                            if ($protocol === 'anthropic') {
                                $emitSse("event: content_block_delta\ndata: " . json_encode([
                                    'type' => 'content_block_delta',
                                    'index' => 0,
                                    'delta' => ['type' => 'text_delta', 'text' => $evt['text_delta']],
                                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n");
                            } else {
                                $emitSse('data: ' . json_encode([
                                    'id' => $msgId,
                                    'object' => 'chat.completion.chunk',
                                    'created' => $created,
                                    'model' => $spec['model'],
                                    'choices' => [['index' => 0, 'delta' => ['content' => $evt['text_delta']], 'finish_reason' => null]],
                                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n");
                            }
                        }
                        if ($evt['stop_reason'] !== null) {
                            $stopReason = $evt['stop_reason'];
                        }
                        if ($evt['leaf_uuid'] !== null) {
                            $leafUuid = $evt['leaf_uuid'];
                        }
                        if ($evt['error'] !== null) {
                            $streamError = $evt['error'];
                        }
                    }
                }

                if ($streamError !== null && !$sentOpenHeader) {
                    if ($protocol === 'anthropic') {
                        $emitSse("event: error\ndata: " . json_encode($this->security->anthropicErrorEnvelope(502, $streamError), JSON_UNESCAPED_SLASHES) . "\n\n");
                    } else {
                        $emitSse('data: ' . json_encode($this->security->apiErrorEnvelope(502, $streamError), JSON_UNESCAPED_SLASHES) . "\n\ndata: [DONE]\n\n");
                    }
                } else {
                    $ensureOpenHeader();
                    $normalizedStop = $stopReason ?: 'end_turn';
                    $estOut = max($outputTokens, max(1, (int) ceil(strlen($text) / 4)));
                    $estIn = max($inputTokens, max(1, (int) ceil(strlen((string) $convState['prompt']) / 4)));

                    if ($protocol === 'anthropic') {
                        if ($blockOpen) {
                            $emitSse("event: content_block_stop\ndata: " . json_encode(['type' => 'content_block_stop', 'index' => 0]) . "\n\n");
                        }
                        $emitSse("event: message_delta\ndata: " . json_encode([
                            'type' => 'message_delta',
                            'delta' => ['stop_reason' => $normalizedStop, 'stop_sequence' => null],
                            'usage' => ['output_tokens' => $estOut],
                        ], JSON_UNESCAPED_SLASHES) . "\n\n");
                        $emitSse("event: message_stop\ndata: " . json_encode(['type' => 'message_stop']) . "\n\n");
                    } else {
                        $emitSse('data: ' . json_encode([
                            'id' => $msgId,
                            'object' => 'chat.completion.chunk',
                            'created' => $created,
                            'model' => $spec['model'],
                            'choices' => [['index' => 0, 'delta' => new \stdClass(), 'finish_reason' => 'stop']],
                            'usage' => ['prompt_tokens' => $estIn, 'completion_tokens' => $estOut, 'total_tokens' => $estIn + $estOut],
                        ], JSON_UNESCAPED_SLASHES) . "\n\n");
                        $emitSse("data: [DONE]\n\n");
                    }

                    $this->finalizeConversationState($token, $orgId, $convState, $spec, [
                        'text' => $text,
                        'thinking' => $thinking,
                        'leaf_uuid' => $leafUuid,
                        'stop_reason' => $normalizedStop,
                        'input_tokens' => $estIn,
                        'output_tokens' => $estOut,
                        'error' => null,
                    ], $localConvId);
                }
            } catch (\Throwable $e) {
                $streamError = $this->rewriter->scrubSecrets($e->getMessage());
            } finally {
                $result = $observer->finish($streamError !== null, $streamError);
                $this->notifyStreamObserver($streamError === null ? 'completed' : 'failed', $result['telemetry'], $request, '/v1/' . ($protocol === 'anthropic' ? 'messages' : 'chat/completions'), $token);
                $this->pool->release($token, $streamError === null, $streamError === null ? 200 : 502, $streamError);
            }
        }, 200, $headers);
    }

    /**
     * @return array{text: string, thinking: string, leaf_uuid: ?string, stop_reason: string, input_tokens: int, output_tokens: int, error: ?string}
     */
    protected function consumeUpstreamToSummary(\Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse $upstream, bool $isSse): array
    {
        $raw = '';
        $upstream->readStreamChunks(static function (string $chunk) use (&$raw): void {
            $raw .= $chunk;
        });

        if (!$isSse) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && is_string($decoded['completion'] ?? null)) {
                $txt = $decoded['completion'];
                return [
                    'text' => $txt,
                    'thinking' => '',
                    'leaf_uuid' => is_string($decoded['uuid'] ?? null) ? $decoded['uuid'] : null,
                    'stop_reason' => (string) ($decoded['stop_reason'] ?? 'end_turn'),
                    'input_tokens' => 0,
                    'output_tokens' => max(1, (int) ceil(strlen($txt) / 4)),
                    'error' => null,
                ];
            }
            if (is_array($decoded) && isset($decoded['error'])) {
                $msg = is_array($decoded['error']) ? (string) ($decoded['error']['message'] ?? json_encode($decoded['error'])) : (string) $decoded['error'];
                return ['text' => '', 'thinking' => '', 'leaf_uuid' => null, 'stop_reason' => 'error', 'input_tokens' => 0, 'output_tokens' => 0, 'error' => $this->rewriter->scrubSecrets($msg)];
            }
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $this->rewriter->scrubSecrets($raw));
        $blocks = preg_split("/\n\n+/", $normalized) ?: [];
        $text = '';
        $thinking = '';
        $leafUuid = null;
        $stopReason = 'end_turn';
        $inputTokens = 0;
        $outputTokens = 0;
        $error = null;

        foreach ($blocks as $block) {
            $evt = $this->parseSseBlock($block);
            if ($evt === null) {
                continue;
            }
            $text .= $evt['text_delta'];
            $thinking .= $evt['thinking_delta'];
            if ($evt['leaf_uuid'] !== null) {
                $leafUuid = $evt['leaf_uuid'];
            }
            if ($evt['stop_reason'] !== null) {
                $stopReason = $evt['stop_reason'];
            }
            $inputTokens = max($inputTokens, $evt['input_tokens']);
            $outputTokens = max($outputTokens, $evt['output_tokens']);
            if ($evt['error'] !== null) {
                $error = $evt['error'];
            }
        }

        return [
            'text' => $text,
            'thinking' => $thinking,
            'leaf_uuid' => $leafUuid,
            'stop_reason' => $stopReason,
            'input_tokens' => $inputTokens,
            'output_tokens' => max($outputTokens, max(0, (int) ceil(strlen($text) / 4))),
            'error' => $error,
        ];
    }

    /**
     * @return array{text_delta: string, thinking_delta: string, leaf_uuid: ?string, stop_reason: ?string, input_tokens: int, output_tokens: int, error: ?string}|null
     */
    protected function parseSseBlock(string $block): ?array
    {
        $eventName = null;
        $dataLines = [];
        foreach (explode("\n", $block) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (str_starts_with($trimmed, 'event:')) {
                $eventName = trim(substr($trimmed, 6));
            } elseif (str_starts_with($trimmed, 'data:')) {
                $dataLines[] = ltrim(substr($trimmed, 5));
            }
        }

        if ($dataLines === []) {
            return null;
        }

        $rawData = implode("\n", $dataLines);
        if ($rawData === '[DONE]') {
            return null;
        }

        $decoded = json_decode($rawData, true);
        if (!is_array($decoded)) {
            return null;
        }

        $type = (string) ($decoded['type'] ?? $eventName ?? '');
        $out = [
            'text_delta' => '',
            'thinking_delta' => '',
            'leaf_uuid' => null,
            'stop_reason' => null,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'error' => null,
        ];

        if ($type === 'completion' && is_string($decoded['completion'] ?? null)) {
            $out['text_delta'] = $decoded['completion'];
            if (!empty($decoded['stop_reason']) && is_string($decoded['stop_reason'])) {
                $out['stop_reason'] = $decoded['stop_reason'];
            }
            if (!empty($decoded['message']['uuid']) && is_string($decoded['message']['uuid'])) {
                $out['leaf_uuid'] = $decoded['message']['uuid'];
            }
            return $out;
        }

        if ($type === 'message_start' && is_array($decoded['message'] ?? null)) {
            $msg = $decoded['message'];
            if (!empty($msg['uuid']) && is_string($msg['uuid'])) {
                $out['leaf_uuid'] = $msg['uuid'];
            }
            if (isset($msg['usage']['input_tokens'])) {
                $out['input_tokens'] = (int) $msg['usage']['input_tokens'];
            }
            return $out;
        }

        if ($type === 'content_block_delta' && is_array($decoded['delta'] ?? null)) {
            $delta = $decoded['delta'];
            if (($delta['type'] ?? '') === 'text_delta' && is_string($delta['text'] ?? null)) {
                $out['text_delta'] = $delta['text'];
            } elseif (($delta['type'] ?? '') === 'thinking_delta' && is_string($delta['thinking'] ?? null)) {
                $out['thinking_delta'] = $delta['thinking'];
            }
            return $out;
        }

        if ($type === 'message_delta') {
            if (!empty($decoded['delta']['stop_reason']) && is_string($decoded['delta']['stop_reason'])) {
                $out['stop_reason'] = $decoded['delta']['stop_reason'];
            }
            if (isset($decoded['usage']['output_tokens'])) {
                $out['output_tokens'] = (int) $decoded['usage']['output_tokens'];
            }
            return $out;
        }

        if ($type === 'error') {
            $msg = $decoded['error']['message'] ?? $decoded['message'] ?? 'Claude stream error';
            $out['error'] = is_string($msg) ? $this->rewriter->scrubSecrets($msg) : 'Claude stream error';
            return $out;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $convState
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $collected
     */
    protected function finalizeConversationState(
        ClaudeMirrorToken $token,
        string $orgId,
        array $convState,
        array $spec,
        array $collected,
        ?string $forcedLocalId = null
    ): ?string {
        if (!empty($spec['one_shot'])) {
            return null;
        }

        /** @var ClaudeMirrorConversation|null $conv */
        $conv = $convState['local_conversation'];
        $history = array_map(static fn (array $m): array => [
            'role' => $m['role'],
            'content' => $m['content'],
        ], $spec['messages']);
        $history[] = [
            'role' => 'assistant',
            'content' => (string) $collected['text'],
        ];

        $firstUser = '';
        foreach ($history as $m) {
            if ($m['role'] === 'user' && trim((string) $m['content']) !== '') {
                $firstUser = trim((string) $m['content']);
                break;
            }
        }

        if ($conv === null) {
            $conv = new ClaudeMirrorConversation([
                'conversation_id' => $forcedLocalId ?: ('cm_' . Str::random(18)),
                'upstream_conversation_uuid' => $convState['upstream_uuid'],
                'org_id' => $orgId,
                'token_id' => $token->getKey(),
                'model' => $spec['model'],
                'title' => mb_strimwidth($firstUser ?: 'Untitled chat', 0, 80, '…'),
            ]);
        }

        $conv->org_id = $orgId;
        $conv->token_id = (int) $token->getKey();
        $conv->model = $spec['model'];
        if (!empty($collected['leaf_uuid'])) {
            $conv->last_leaf_message_uuid = (string) $collected['leaf_uuid'];
        }
        $conv->setMessages($history);
        $conv->transcript_hash = $this->computeTranscriptHash($history);
        $conv->request_count = (int) $conv->request_count + 1;
        $conv->last_active_at = now();
        $conv->save();

        return $conv->conversation_id;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    protected function computeTranscriptHash(array $messages): string
    {
        $normalized = array_map(static fn (array $m): array => [
            'role' => (string) ($m['role'] ?? 'user'),
            'content' => trim((string) ($m['content'] ?? '')),
        ], $messages);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed> $collected
     * @return array<string, mixed>
     */
    protected function formatAnthropicJson(array $collected, string $model): array
    {
        $content = [];
        if ($collected['thinking'] !== '') {
            $content[] = ['type' => 'thinking', 'thinking' => $collected['thinking']];
        }
        $content[] = ['type' => 'text', 'text' => $collected['text']];

        return [
            'id' => 'msg_' . Str::random(24),
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => $content,
            'stop_reason' => $collected['stop_reason'] ?: 'end_turn',
            'stop_sequence' => null,
            'usage' => [
                'input_tokens' => (int) $collected['input_tokens'],
                'output_tokens' => (int) $collected['output_tokens'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $collected
     * @return array<string, mixed>
     */
    protected function formatOpenAiJson(array $collected, string $model): array
    {
        $in = (int) $collected['input_tokens'];
        $out = (int) $collected['output_tokens'];

        return [
            'id' => 'chatcmpl-' . Str::random(24),
            'object' => 'chat.completion',
            'created' => time(),
            'model' => $model,
            'choices' => [[
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => (string) $collected['text'],
                ],
                'finish_reason' => 'stop',
            ]],
            'usage' => [
                'prompt_tokens' => $in,
                'completion_tokens' => $out,
                'total_tokens' => $in + $out,
            ],
        ];
    }

    protected function errorResponse(string $protocol, int $status, string $message): Response
    {
        $body = $protocol === 'anthropic'
            ? $this->security->anthropicErrorEnvelope($status, $message)
            : $this->security->apiErrorEnvelope($status, $message);

        return response()->json($body, $status);
    }

    protected function formatUpstreamErrorMessage(int $status, string $raw): string
    {
        $clean = $this->rewriter->scrubSecrets($raw);
        $lower = strtolower($clean);
        if (str_contains($lower, 'just a moment') || str_contains($lower, 'challenges.cloudflare.com') || (str_contains($lower, '<html') && $status === 403)) {
            return 'Cloudflare challenged direct PHP request (HTTP 403). Enable Sidecar TLS relay or attach a fresh cf_clearance cookie matching your browser User-Agent.';
        }

        if ($clean === '') {
            return "Upstream Claude error (HTTP {$status}).";
        }

        $decoded = json_decode($clean, true);
        if (is_array($decoded) && is_string($decoded['error']['message'] ?? null)) {
            return "Upstream Claude error (HTTP {$status}): " . $decoded['error']['message'];
        }

        return mb_strimwidth($clean, 0, 260, '…');
    }

    /**
     * @param array<string, mixed> $telemetry
     */
    protected function notifyStreamObserver(string $event, array $telemetry, Request $request, string $path, ClaudeMirrorToken $token): void
    {
        $observer = ClaudeMirror::resolveBackendStreamObserver();
        if ($observer !== null) {
            $observer($event, $telemetry, $request, $path, ['token' => $token]);
        }
    }
}
