<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('claude-mirror.storage.conversations_table', 'claude_mirror_conversations');

        if (!Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $table): void {
                $table->id();
                $table->string('conversation_id', 128)->unique();
                $table->string('upstream_conversation_uuid', 128)->nullable()->index();
                $table->string('org_id', 128)->nullable()->index();
                $table->unsignedBigInteger('token_id')->nullable()->index();
                $table->string('model', 128)->default('claude-sonnet-5-5');
                $table->string('title', 255)->nullable();
                $table->string('last_leaf_message_uuid', 128)->nullable();
                $table->longText('messages_json')->nullable();
                $table->string('transcript_hash', 64)->nullable()->index();
                $table->unsignedInteger('request_count')->default(0);
                $table->timestamp('last_active_at')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $table = (string) config('claude-mirror.storage.conversations_table', 'claude_mirror_conversations');
        Schema::dropIfExists($table);
    }
};
