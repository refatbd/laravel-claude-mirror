<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorConversation;
use Refatbd\LaravelClaudeMirror\Services\ClaudeGatewayService;
use Refatbd\LaravelClaudeMirror\Services\ClaudeModelCatalog;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves Anthropic (/v1/messages) & OpenAI (/v1/chat/completions, /v1/models) gateway endpoints
 * alongside native Playground/conversation/file APIs under /claude-mirror/api/*.
 */
class ApiGatewayController extends Controller
{
    public function __construct(
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeModelCatalog $catalog,
        protected ClaudeGatewayService $gateway,
        protected SecurityService $security,
        protected MirrorCache $cache
    ) {}

    public function models(): Response
    {
        $token = $this->pool->acquire();
        try {
            $models = $this->catalog->listModels($token);
        } finally {
            if ($token) {
                $this->pool->release($token, true);
            }
        }

        $data = array_map(static fn (array $m): array => [
            'id' => (string) $m['id'],
            'object' => 'model',
            'created' => 1733356800,
            'created_at' => '2025-12-05T00:00:00Z',
            'type' => 'model',
            'owned_by' => 'anthropic',
            'display_name' => (string) ($m['name'] ?? $m['id']),
            'name' => (string) ($m['name'] ?? $m['id']),
            'minimum_tier' => (string) ($m['minimum_tier'] ?? 'free'),
            'disabled' => (bool) ($m['disabled'] ?? false),
            'capabilities' => $m['capabilities'] ?? [],
        ], $models);

        return response()->json([
            'object' => 'list',
            'data' => $data,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function messages(Request $request): Response
    {
        return $this->gateway->handleMessages($request);
    }

    public function chatCompletions(Request $request): Response
    {
        return $this->gateway->handleChatCompletions($request);
    }

    public function capabilities(): Response
    {
        $openaiPrefix = '/' . trim((string) config('claude-mirror.routes.openai_prefix', 'v1'), '/');
        $mirrorApiPrefix = '/' . trim((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), '/');

        return response()->json([
            'package' => 'refatbd/laravel-claude-mirror',
            'version' => '2.0.0',
            'protocols' => [
                'anthropic_messages' => $openaiPrefix . '/messages',
                'openai_chat_completions' => $openaiPrefix . '/chat/completions',
                'models' => $openaiPrefix . '/models',
                'claude_web_proxy' => '/',
            ],
            'features' => [
                'streaming_sse' => true,
                'multi_turn_continuation' => true,
                'inline_images_and_attachments' => true,
                'artifacts_isolation' => (string) config('claude-mirror.artifacts.mode', 'subpath'),
                'transport_driver' => (string) config('claude-mirror.transport.driver', 'guzzle'),
                'redis_active' => $this->cache->isRedisActive(),
                'native_api_prefix' => $mirrorApiPrefix,
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function nativeModels(): Response
    {
        $token = $this->pool->acquire();
        try {
            $models = $this->catalog->listModels($token);
        } finally {
            if ($token) {
                $this->pool->release($token, true);
            }
        }

        return response()->json(['models' => $models], 200, ['Cache-Control' => 'no-store']);
    }

    public function conversations(Request $request): Response
    {
        $limit = max(1, min(100, (int) $request->query('limit', 25)));
        $rows = ClaudeMirrorConversation::orderByDesc('last_active_at')
            ->orderByDesc('id')
            ->take($limit)
            ->get()
            ->map(static fn (ClaudeMirrorConversation $c): array => [
                'conversation_id' => $c->conversation_id,
                'model' => $c->model,
                'title' => $c->title,
                'request_count' => $c->request_count,
                'last_active_at' => $c->last_active_at?->toIso8601String(),
                'message_count' => count($c->getMessages()),
            ]);

        return response()->json(['conversations' => $rows], 200, ['Cache-Control' => 'no-store']);
    }

    public function searchConversations(Request $request): Response
    {
        $q = strtolower(trim((string) $request->query('q', '')));
        $rows = ClaudeMirrorConversation::orderByDesc('last_active_at')
            ->take(100)
            ->get()
            ->filter(static function (ClaudeMirrorConversation $c) use ($q): bool {
                if ($q === '') {
                    return true;
                }
                if (str_contains(strtolower((string) $c->title), $q) || str_contains(strtolower((string) $c->conversation_id), $q)) {
                    return true;
                }
                return str_contains(strtolower((string) $c->messages_json), $q);
            })
            ->take(25)
            ->values()
            ->map(static fn (ClaudeMirrorConversation $c): array => [
                'conversation_id' => $c->conversation_id,
                'model' => $c->model,
                'title' => $c->title,
                'request_count' => $c->request_count,
                'last_active_at' => $c->last_active_at?->toIso8601String(),
            ]);

        return response()->json(['conversations' => $rows], 200, ['Cache-Control' => 'no-store']);
    }

    public function showConversation(string $id): Response
    {
        $conv = ClaudeMirrorConversation::where('conversation_id', $id)->first();
        if (!$conv) {
            return response()->json(['error' => 'Conversation not found'], 404);
        }

        return response()->json([
            'conversation_id' => $conv->conversation_id,
            'model' => $conv->model,
            'title' => $conv->title,
            'request_count' => $conv->request_count,
            'last_active_at' => $conv->last_active_at?->toIso8601String(),
            'messages' => $conv->getMessages(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function deleteConversation(string $id): Response
    {
        $deleted = ClaudeMirrorConversation::where('conversation_id', $id)->delete();
        if ($deleted === 0) {
            return response()->json(['error' => 'Conversation not found'], 404);
        }

        return response()->json(['ok' => true, 'deleted' => $id]);
    }

    public function exportConversation(string $id, Request $request): Response
    {
        $conv = ClaudeMirrorConversation::where('conversation_id', $id)->first();
        if (!$conv) {
            return response()->json(['error' => 'Conversation not found'], 404);
        }

        $format = strtolower((string) $request->query('format', 'json'));
        if ($format === 'markdown' || $format === 'md') {
            $lines = ['# ' . ($conv->title ?: $conv->conversation_id), ''];
            foreach ($conv->getMessages() as $m) {
                $role = ucfirst((string) ($m['role'] ?? 'user'));
                $lines[] = "## {$role}";
                $lines[] = (string) ($m['content'] ?? '');
                $lines[] = '';
            }
            return response(implode("\n", $lines), 200, [
                'Content-Type' => 'text/markdown; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $conv->conversation_id . '.md"',
            ]);
        }

        return response()->json([
            'conversation_id' => $conv->conversation_id,
            'model' => $conv->model,
            'title' => $conv->title,
            'messages' => $conv->getMessages(),
        ]);
    }

    public function uploadFile(Request $request): Response
    {
        $uploaded = $request->file('file');
        if (!$uploaded || !$uploaded->isValid()) {
            return response()->json(['error' => 'A valid file upload under field `file` is required.'], 422);
        }

        $name = (string) $uploaded->getClientOriginalName();
        $mime = (string) ($uploaded->getMimeType() ?: 'application/octet-stream');
        $bytes = (string) ($uploaded->getContent() ?: '');
        $size = strlen($bytes);

        $isText = str_starts_with($mime, 'text/')
            || in_array(strtolower((string) pathinfo($name, PATHINFO_EXTENSION)), ['txt', 'md', 'json', 'csv', 'php', 'js', 'ts', 'py', 'html', 'css', 'xml', 'yml', 'yaml', 'log', 'sql'], true);

        if ($isText && $size <= 512 * 1024) {
            return response()->json([
                'kind' => 'attachment',
                'attachment' => [
                    'file_name' => $name,
                    'file_type' => $mime,
                    'file_size' => $size,
                    'extracted_content' => $bytes,
                ],
            ]);
        }

        if (str_starts_with($mime, 'image/') && $size <= 10 * 1024 * 1024) {
            return response()->json([
                'kind' => 'image',
                'media_type' => $mime,
                'file_name' => $name,
                'base64' => base64_encode($bytes),
            ]);
        }

        $token = $this->pool->acquire();
        if (!$token || !$token->org_id) {
            if ($token) {
                $this->pool->release($token, true);
            }
            return response()->json(['error' => 'Active Claude account with org_id required for binary upload.'], 503);
        }

        try {
            $fileUuid = $this->gateway->uploadBinaryMedia($token, $token->org_id, $name, $mime, $bytes);
            if ($fileUuid === null) {
                return response()->json(['error' => 'Upstream Claude rejected binary upload.'], 502);
            }

            return response()->json([
                'kind' => 'uploaded_file',
                'file_uuid' => $fileUuid,
                'file_name' => $name,
                'file_type' => $mime,
            ]);
        } finally {
            $this->pool->release($token, true);
        }
    }
}
