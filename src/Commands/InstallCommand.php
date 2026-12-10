<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Refatbd\LaravelClaudeMirror\Services\SharedHostingSetup;

class InstallCommand extends Command
{
    protected $signature = 'claude-mirror:install
        {--force : Overwrite existing published config}
        {--server= : Optional web server target (apache, webuzo, nginx, litespeed, caddy, octane)}
        {--shared-hosting : Configure PHP streams and shared hosting server rules}
        {--voice : Generate private configuration for the hosting WebSocket routes}
        {--voice-relay=caddy : WebSocket relay mode (apache or caddy)}
        {--voice-port=8788 : Loopback listener port for the generated relay}
        {--voice-origin= : Public Laravel origin for relay authorization (defaults to APP_URL)}
        {--apache-account= : Unprivileged user:group for the Apache authorizer (cPanel account by default)}
        {--apache-ca-file= : Trusted CA bundle for Apache upstream TLS}';

    protected $description = 'Publish Laravel Claude Mirror configuration, ensure gateway API key, and run migrations';

    public function handle(SharedHostingSetup $sharedHosting): int
    {
        $server = strtolower(trim((string) ($this->option('server') ?? '')));
        if ($this->option('voice') && !$this->option('shared-hosting')) {
            $this->error('Use --voice together with --shared-hosting.');

            return self::FAILURE;
        }

        if ($this->option('voice') && $this->option('voice-relay') === 'apache'
            && !in_array($server, ['', 'apache', 'webuzo'], true)) {
            $this->error('The native voice setup requires an Apache virtual host.');

            return self::FAILURE;
        }

        $this->call('vendor:publish', [
            '--tag' => 'claude-mirror-config',
            '--force' => (bool) $this->option('force'),
        ]);

        if (\Refatbd\LaravelClaudeMirror\ClaudeMirror::$runsMigrations) {
            if ($this->call('migrate', ['--force' => (bool) $this->option('shared-hosting')]) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        $this->ensureApiKey();
        $this->removeEmptyStarterFavicon();

        if ($this->option('shared-hosting')) {
            try {
                $voiceDirectory = $sharedHosting->configure(
                    (bool) $this->option('voice'),
                    (string) ($this->option('voice-origin') ?: config('app.url')),
                    (string) $this->option('voice-port'),
                    (string) $this->option('voice-relay'),
                    (string) $this->option('apache-account'),
                    (string) $this->option('apache-ca-file'),
                );
            } catch (\Throwable $exception) {
                $this->error('Shared hosting setup failed: ' . ($exception instanceof \InvalidArgumentException
                    ? $exception->getMessage() : 'check PHP HTTPS streams, migrations, and write permissions.'));

                return self::FAILURE;
            }
            if ($this->laravel->configurationIsCached()) {
                $this->call('config:clear');
            }
            $server = $server !== '' ? $server : 'apache';
            $this->info('Shared hosting transport: php_stream.');
            if ($voiceDirectory !== null) {
                $this->info("Voice relay and vhost rules generated under {$voiceDirectory}.");
            }
        }

        if ($server !== '') {
            $args = ['target' => $server];
            if (in_array($server, ['apache', 'webuzo', 'litespeed', 'openlitespeed'], true)) {
                $args['--write'] = true;
            } else {
                $args['--vhost'] = true;
            }
            if ($this->call('claude-mirror:server', $args) !== self::SUCCESS) {
                return self::FAILURE;
            }
        }

        $this->info('Laravel Claude Mirror installed cleanly.');
        return self::SUCCESS;
    }

    protected function ensureApiKey(): void
    {
        $envPath = $this->laravel->environmentFilePath();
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
