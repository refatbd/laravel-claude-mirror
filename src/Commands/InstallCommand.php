<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'claude-mirror:install {--force : Overwrite existing published config}';

    protected $description = 'Publish Laravel Claude Mirror configuration and run database migrations';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'claude-mirror-config',
            '--force' => (bool) $this->option('force'),
        ]);

        if (\Refatbd\LaravelClaudeMirror\ClaudeMirror::$runsMigrations) {
            $this->call('migrate');
        }

        $this->info('Laravel Claude Mirror installed cleanly.');
        return self::SUCCESS;
    }
}
