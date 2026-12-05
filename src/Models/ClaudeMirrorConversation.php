<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tracks programmatic /v1 and Playground conversations mapped to upstream Claude.ai UUIDs.
 */
class ClaudeMirrorConversation extends Model
{
    protected $table = 'claude_mirror_conversations';

    public function getTable(): string
    {
        return (string) config('claude-mirror.storage.conversations_table', $this->table);
    }

    protected $fillable = [
        'conversation_id',
        'upstream_conversation_uuid',
        'org_id',
        'token_id',
        'model',
        'title',
        'last_leaf_message_uuid',
        'messages_json',
        'transcript_hash',
        'request_count',
        'last_active_at',
    ];

    protected $casts = [
        'token_id' => 'integer',
        'request_count' => 'integer',
        'last_active_at' => 'datetime',
    ];

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getMessages(): array
    {
        if (!is_string($this->messages_json) || $this->messages_json === '') {
            return [];
        }

        $decoded = json_decode($this->messages_json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     */
    public function setMessages(array $messages): void
    {
        $this->messages_json = json_encode($messages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
