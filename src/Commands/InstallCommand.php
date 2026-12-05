<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;

class InstallCommand extends Command
{
    protected $signature = 'claude-mirror:install
        {--force : Overwrite existing published config}
        {--server= : Optional web server target (apache, webuzo, nginx, litespeed, caddy, octane)}';

    protected $description = 'Publish Laravel Claude Mirror configuration, ensure gateway API key, and run migrations';

    public function handle(): int
    {
        $this->call('vendor:publish', [
            '--tag' => 'claude-mirror-config',
            '--force' => (bool) $this->option('force'),
        ]);

        if (\Refatbd\LaravelClaudeMirror\ClaudeMirror::$runsMigrations) {
            $this->call('migrate');
        }

        $this->ensureApiKey();
        $this->removeEmptyStarterFavicon();

        $server = strtolower(trim((string) ($this->option('server') ?? '')));
        if ($server !== '') {
            $args = ['target' => $server];
            if (in_array($server, ['apache', 'webuzo', 'litespeed', 'openlitespeed'], true)) {
                $args['--write'] = true;
            } else {
                $args['--vhost'] = true;
            }
            $this->call('claude-mirror:server', $args);
        }

        $this->info('Laravel Claude Mirror installed cleanly.');
        return self::SUCCESS;
    }

    protected function ensureApiKey(): void
    {
        $envPath = function_exists('base_path') ? base_path('.env') : '';
        if ($envPath === '' || !is_file($envPath)) {
            return;
        }

        $content = (string) file_get_contents($envPath);
        if (!str_contains($content, 'CLAUDE_MIRROR_API_KEY')) {
            $key = 'sk-claude-mirror-' . Str::random(36);
            file_put_contents($envPath, PHP_EOL . "CLAUDE_MIRROR_API_KEY={$key}" . PHP_EOL, FILE_APPEND);
            $this->info('Generated CLAUDE_MIRROR_API_KEY in .env.');
        }
    }

    /**
     * Remove Laravel's 0-byte starter favicon placeholder so Chrome does not re-fetch it uncached on SPA transitions.
     */
    protected function removeEmptyStarterFavicon(): void
    {
        $faviconPath = function_exists('public_path') ? public_path('favicon.ico') : '';
        if ($faviconPath !== '' && is_file($faviconPath) && filesize($faviconPath) === 0) {
            if (@unlink($faviconPath)) {
                $this->info('Removed empty 0-byte public/favicon.ico stub so proxied favicon caching works cleanly.');
            }
        }
    }
}
