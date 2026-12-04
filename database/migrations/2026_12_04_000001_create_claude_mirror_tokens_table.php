<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = (string) config('claude-mirror.storage.tokens_table', 'claude_mirror_tokens');

        if (!Schema::hasTable($table)) {
            Schema::create($table, function (Blueprint $table): void {
                $table->id();
                $table->string('name')->nullable();
                $table->string('email')->nullable()->index();
                $table->text('session_key');
                $table->string('token_hash', 64)->unique();
                $table->text('cf_clearance')->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->text('proxy_url')->nullable();
                $table->string('org_id', 128)->nullable()->index();
                $table->string('plan_type', 32)->default('free');
                $table->text('account_meta')->nullable();
                $table->string('status', 32)->default('active')->index();
                $table->unsignedInteger('active_requests')->default(0)->index();
                $table->unsignedBigInteger('total_requests')->default(0);
                $table->unsignedInteger('consecutive_errors')->default(0);
                $table->timestamp('cooldown_until')->nullable()->index();
                $table->timestamp('last_used_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        $table = (string) config('claude-mirror.storage.tokens_table', 'claude_mirror_tokens');
        Schema::dropIfExists($table);
    }
};
