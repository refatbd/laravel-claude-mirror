<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;

class ListTokensCommand extends Command
{
    protected $signature = 'claude-mirror:token-list';

    protected $description = 'List all configured Claude.ai session tokens in the pool';

    public function handle(): int
    {
        $rows = ClaudeMirrorToken::orderBy('id')->get()->map(static fn (ClaudeMirrorToken $t): array => [
            'id' => $t->id,
            'name' => $t->name ?: '-',
            'org_id' => $t->org_id ?: '-',
            'plan' => $t->plan_type,
            'status' => $t->status,
            'active' => $t->active_requests,
            'total' => $t->total_requests,
        ])->all();

        if ($rows === []) {
            $this->warn('No Claude session tokens configured.');
            return self::SUCCESS;
        }

        $this->table(['ID', 'Name', 'Org UUID', 'Plan', 'Status', 'Active', 'Total'], $rows);
        return self::SUCCESS;
    }
}
