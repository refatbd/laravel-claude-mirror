<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorConversation;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ApiGatewayTest extends TestCase
{
    public function test_models_endpoint_parses_live_bootstrap_and_enforces_api_key(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-models-test',
            'org_id' => 'org-models-1',
            'status' => 'active',
        ]);

        config()->set('claude-mirror.api_key', 'sk-claude-gw-secret');
        $this->getJson('/v1/models')->assertStatus(401)->assertJsonPath('error.code', 'invalid_api_key');

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                if (str_contains($url, '/app_start')) {
                    return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                        'model_selector_config' => [[
                            'id' => 'chat',
                            'models' => [
                                ['id' => 'claude-sonnet-5-5', 'name' => 'Sonnet 5.5', 'description' => 'Fast smart model', 'disabled' => false],
                                ['id' => 'claude-opus-5-5', 'name' => 'Opus 5.5', 'description' => 'Deep reasoning', 'disabled' => true, 'disabled_reason' => ['required_plan' => 'pro']],
                            ],
                        ]],
                        'claude_ai_available_models' => [
                            'models' => [
                                ['model_id' => 'claude-sonnet-5-5', 'minimum_tier' => 'free'],
                                ['model_id' => 'claude-opus-5-5', 'minimum_tier' => 'pro'],
                            ],
                        ],
                    ], JSON_THROW_ON_ERROR));
                }
                return new TransportResponse(404, [], '');
            }
        });

        $res = $this->withHeaders(['Authorization' => 'Bearer sk-claude-gw-secret'])->getJson('/v1/models');
        $res->assertStatus(200)
            ->assertJsonPath('object', 'list')
            ->assertJsonPath('data.0.id', 'claude-sonnet-5-5')
            ->assertJsonPath('data.0.display_name', 'Sonnet 5.5')
            ->assertJsonPath('data.1.id', 'claude-opus-5-5')
            ->assertJsonPath('data.1.minimum_tier', 'pro');
    }

    public function test_anthropic_messages_endpoint_handles_json_sse_and_x_api_key_auth(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-anthropic-gw',
            'org_id' => 'org-ant-1',
            'status' => 'active',
        ]);

        config()->set('claude-mirror.api_key', 'sk-ant-gw-key');

        $this->postJson('/v1/messages', [
            'model' => 'sonnet',
            'messages' => [['role' => 'user', 'content' => 'Hello Claude']],
        ])->assertStatus(401)->assertJson(['type' => 'error', 'error' => ['type' => 'authentication_error']]);

        $captured = [];
        $this->app->instance(ClaudeTransportInterface::class, new class($captured) implements ClaudeTransportInterface {
            public function __construct(private array &$captured) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'body' => $options['body'] ?? null];
                if (str_ends_with($url, '/chat_conversations')) {
                    return new TransportResponse(201, ['Content-Type' => ['application/json']], json_encode(['uuid' => 'up-conv-1']));
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/event-stream; charset=utf-8']],
                    "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"uuid\":\"msg-leaf-1\",\"usage\":{\"input_tokens\":14}}}\n\nevent: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"thinking_delta\",\"thinking\":\"Reasoning...\"}}\n\nevent: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Hello from Claude!\"}}\n\nevent: message_delta\ndata: {\"type\":\"message_delta\",\"delta\":{\"stop_reason\":\"end_turn\"},\"usage\":{\"output_tokens\":7}}\n\nevent: message_stop\ndata: {\"type\":\"message_stop\"}\n\n"
                );
            }
        });

        $jsonRes = $this->withHeaders(['x-api-key' => 'sk-ant-gw-key'])->postJson('/v1/messages', [
            'model' => 'sonnet',
            'system' => 'Be concise.',
            'messages' => [['role' => 'user', 'content' => 'Say hi']],
            'stream' => false,
        ]);

        $jsonRes->assertStatus(200)
            ->assertJsonPath('type', 'message')
            ->assertJsonPath('role', 'assistant')
            ->assertJsonPath('model', 'claude-sonnet-5-5')
            ->assertJsonPath('content.0.type', 'thinking')
            ->assertJsonPath('content.1.type', 'text')
            ->assertJsonPath('content.1.text', 'Hello from Claude!')
            ->assertJsonPath('stop_reason', 'end_turn');

        $convId = $jsonRes->headers->get('X-Mirror-Conversation-Id');
        $this->assertNotEmpty($convId);

        // SSE streaming Anthropic format + continuation on existing conversation
        $streamRes = $this->withHeaders(['x-api-key' => 'sk-ant-gw-key'])->postJson('/v1/messages', [
            'model' => 'claude-sonnet-5-5',
            'conversation_id' => $convId,
            'messages' => [
                ['role' => 'user', 'content' => 'Say hi'],
                ['role' => 'assistant', 'content' => 'Hello from Claude!'],
                ['role' => 'user', 'content' => 'Follow up'],
            ],
            'stream' => true,
        ]);

        $streamRes->assertStatus(200);
        $sseBody = $streamRes->streamedContent();
        $this->assertStringContainsString('event: message_start', $sseBody);
        $this->assertStringContainsString('event: content_block_delta', $sseBody);
        $this->assertStringContainsString('Hello from Claude!', $sseBody);
        $this->assertStringContainsString('event: message_stop', $sseBody);

        // Third request did NOT recreate conversation, reused upstream UUID + parent_message_uuid leaf
        $completionBody = json_decode((string) $captured[2]['body'], true);
        $this->assertSame('msg-leaf-1', $completionBody['parent_message_uuid']);
        $this->assertSame('Follow up', $completionBody['prompt']);
    }

    public function test_openai_chat_completions_supports_sse_and_automatic_failover_across_tokens(): void
    {
        $badToken = ClaudeMirrorToken::create([
            'name' => 'Rate Limited First',
            'session_key' => 'sk-ant-sid01-failover-bad',
            'org_id' => 'org-bad',
            'status' => 'active',
            'active_requests' => 0,
        ]);
        $goodToken = ClaudeMirrorToken::create([
            'name' => 'Healthy Second',
            'session_key' => 'sk-ant-sid01-failover-good',
            'org_id' => 'org-good',
            'status' => 'active',
            'active_requests' => 1,
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                if (str_contains($url, 'org-bad')) {
                    return new TransportResponse(429, ['Content-Type' => ['application/json']], '{"error":"rate_limit"}');
                }
                if (str_ends_with($url, '/chat_conversations')) {
                    return new TransportResponse(201, ['Content-Type' => ['application/json']], '{"uuid":"up-good-1"}');
                }
                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/event-stream']],
                    "event: completion\ndata: {\"type\":\"completion\",\"completion\":\"Failover works!\",\"stop_reason\":\"stop_sequence\"}\n\n"
                );
            }
        });

        $res = $this->postJson('/v1/chat/completions', [
            'model' => 'auto',
            'messages' => [['role' => 'user', 'content' => 'Test failover']],
            'stream' => true,
        ]);

        $res->assertStatus(200);
        $stream = $res->streamedContent();
        $this->assertStringContainsString('chat.completion.chunk', $stream);
        $this->assertStringContainsString('Failover works!', $stream);
        $this->assertStringContainsString('data: [DONE]', $stream);

        $this->assertSame('cooldown', $badToken->fresh()->status);
        $this->assertSame('active', $goodToken->fresh()->status);
        $this->assertSame(1, ClaudeMirrorConversation::count());
    }

    public function test_native_conversation_list_search_export_and_upload_routes_work(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-conv-api',
            'org_id' => 'org-conv',
            'status' => 'active',
        ]);

        $conv = ClaudeMirrorConversation::create([
            'conversation_id' => 'cm-api-1',
            'upstream_conversation_uuid' => 'up-1',
            'org_id' => 'org-conv',
            'model' => 'claude-sonnet-5-5',
            'title' => 'Bengali Architecture Review',
            'messages_json' => json_encode([
                ['role' => 'user', 'content' => 'Explain CORS'],
                ['role' => 'assistant', 'content' => 'Dynamic CORS works smoothly.'],
            ]),
            'request_count' => 1,
            'last_active_at' => now(),
        ]);

        $this->getJson('/claude-mirror/api/conversations')
            ->assertStatus(200)
            ->assertJsonPath('conversations.0.conversation_id', 'cm-api-1');

        $this->getJson('/claude-mirror/api/conversations/search?q=CORS')
            ->assertStatus(200)
            ->assertJsonCount(1, 'conversations');

        $this->get('/claude-mirror/api/conversations/cm-api-1/export?format=markdown')
            ->assertStatus(200)
            ->assertSee('Dynamic CORS works smoothly.');

        $txt = UploadedFile::fake()->createWithContent('notes.md', '# Hello Notes');
        $this->post('/claude-mirror/api/files', ['file' => $txt])
            ->assertStatus(200)
            ->assertJsonPath('kind', 'attachment')
            ->assertJsonPath('attachment.extracted_content', '# Hello Notes');

        $this->deleteJson('/claude-mirror/api/conversations/' . $conv->conversation_id)
            ->assertStatus(200)
            ->assertJson(['ok' => true]);
        $this->assertSame(0, ClaudeMirrorConversation::count());
    }

    public function test_gateway_auto_heals_expired_cf_clearance_when_retry_succeeds(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'Healable Account',
            'session_key' => 'sk-ant-sid01-heal-key',
            'cf_clearance' => 'expired-cf-cookie-000',
            'org_id' => 'org-heal-1',
            'status' => 'active',
        ]);

        $seenCookies = [];
        $this->app->instance(ClaudeTransportInterface::class, new class ($seenCookies) implements ClaudeTransportInterface {
            public function __construct(private array &$seenCookies) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $cookie = (string) ($options['headers']['Cookie'] ?? '');
                $this->seenCookies[] = ['url' => $url, 'cookie' => $cookie];

                if (str_ends_with($url, '/chat_conversations')) {
                    return new TransportResponse(201, ['Content-Type' => ['application/json']], json_encode(['uuid' => 'up-heal-1']));
                }

                // Fail 403 whenever stale cf_clearance is attached; succeed cleanly once stripped
                if (str_contains($cookie, 'cf_clearance=expired-cf-cookie-000')) {
                    return new TransportResponse(403, ['Content-Type' => ['text/html'], 'cf-mitigated' => ['challenge']], '<title>Just a moment...</title>');
                }

                return new TransportResponse(
                    200,
                    ['Content-Type' => ['text/event-stream; charset=utf-8']],
                    "event: content_block_delta\ndata: {\"type\":\"content_block_delta\",\"index\":0,\"delta\":{\"type\":\"text_delta\",\"text\":\"Recovered cleanly!\"}}\n\nevent: message_stop\ndata: {\"type\":\"message_stop\"}\n\n"
                );
            }
        });

        $res = $this->postJson('/v1/messages', [
            'model' => 'claude-sonnet-5-5',
            'stream' => false,
            'messages' => [['role' => 'user', 'content' => 'Test healing']],
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('content.0.text', 'Recovered cleanly!');
        $this->assertNull($token->fresh()->cf_clearance);
        $this->assertCount(3, $seenCookies);
        $this->assertStringContainsString('cf_clearance=expired-cf-cookie-000', $seenCookies[1]['cookie']);
        $this->assertStringNotContainsString('cf_clearance=', $seenCookies[2]['cookie']);
    }
}
