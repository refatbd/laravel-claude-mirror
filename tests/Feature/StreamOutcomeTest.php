<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

/**
 * A binary stream carries no events the observer can read, so the controller
 * used to call every one of them complete. A reply that died half way was
 * recorded as a reply that had finished: the token's error count stayed at
 * zero, nothing reached the failure log, and the only place the break showed
 * was the member's screen.
 */
class StreamOutcomeTest extends TestCase
{
    private function tokenAndTransport(bool $breakStream): ClaudeMirrorToken
    {
        $token = ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-binary-stream',
            'org_id' => 'org-bin',
            'status' => 'active',
            'consecutive_errors' => 0,
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class($breakStream) implements ClaudeTransportInterface {
            public function __construct(private bool $breakStream) {}

            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                $break = $this->breakStream;

                return new TransportResponse(
                    200,
                    ['Content-Type' => ['application/connect+proto']],
                    streamDriver: static function (callable $onChunk) use ($break): void {
                        $onChunk("\x00\x00\x00\x00\x05hello");
                        if ($break) {
                            throw new \RuntimeException('Upstream stream ended early: timed out.');
                        }
                        $onChunk("\x02\x00\x00\x00\x02{}");
                    }
                );
            }
        });

        return $token;
    }

    public function test_a_binary_stream_that_breaks_is_recorded_as_a_failure(): void
    {
        $token = $this->tokenAndTransport(true);

        $response = $this->postJson('/api/organizations/org-bin/chat_conversations/conv-1/completion', ['prompt' => 'Hi']);
        $response->assertStatus(200);
        $response->streamedContent();

        $fresh = $token->fresh();
        $this->assertSame(1, (int) $fresh->consecutive_errors, 'A broken binary stream was recorded as a success.');
        $this->assertNotNull($fresh->last_error, 'Nothing was written about why the stream broke.');
        $this->assertSame(0, (int) $fresh->active_requests);
    }

    public function test_a_binary_stream_that_finishes_is_still_recorded_as_a_success(): void
    {
        $token = $this->tokenAndTransport(false);

        $response = $this->postJson('/api/organizations/org-bin/chat_conversations/conv-1/completion', ['prompt' => 'Hi']);
        $response->assertStatus(200);
        $response->streamedContent();

        $fresh = $token->fresh();
        $this->assertSame(0, (int) $fresh->consecutive_errors);
        $this->assertNull($fresh->last_error);
        $this->assertSame(0, (int) $fresh->active_requests);
    }
}
