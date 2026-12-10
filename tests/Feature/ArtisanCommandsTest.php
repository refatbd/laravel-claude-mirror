<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Tests\Feature;

use Illuminate\Support\Facades\File;
use Refatbd\LaravelClaudeMirror\Contracts\ClaudeTransportInterface;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\SharedHostingSetup;
use Refatbd\LaravelClaudeMirror\Services\Transport\TransportResponse;
use Refatbd\LaravelClaudeMirror\Tests\TestCase;

class ArtisanCommandsTest extends TestCase
{
    public function test_health_command_outputs_table_and_json(): void
    {
        ClaudeMirrorToken::create([
            'session_key' => 'sk-ant-sid01-cli-health',
            'org_id' => 'org-cli-1',
            'status' => 'active',
        ]);

        $this->artisan('claude-mirror:health')
            ->expectsOutputToContain('Claude Mirror Status:')
            ->expectsOutputToContain('1 active / 1 total')
            ->assertExitCode(0);

        $this->artisan('claude-mirror:health --json')
            ->expectsOutputToContain('"active": 1')
            ->assertExitCode(0);
    }

    public function test_server_setup_command_prints_vhost_and_updates_htaccess_idempotently(): void
    {
        $tmpHtaccess = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'claude-mirror-test-' . uniqid('', true) . '.htaccess';
        File::put($tmpHtaccess, "# Existing Rules\nRewriteEngine On\n");

        try {
            $this->artisan('claude-mirror:server', [
                'target' => 'apache',
                '--write' => true,
                '--path' => $tmpHtaccess,
            ])->assertExitCode(0);

            $first = (string) File::get($tmpHtaccess);
            $this->assertStringContainsString('# BEGIN LARAVEL CLAUDE MIRROR', $first);
            $this->assertStringContainsString('REDIRECT_HTTP_AUTHORIZATION', $first);

            // Second run must replace cleanly without duplicating blocks
            $this->artisan('claude-mirror:server', [
                'target' => 'webuzo',
                '--write' => true,
                '--path' => $tmpHtaccess,
            ])->assertExitCode(0);

            $second = (string) File::get($tmpHtaccess);
            $this->assertSame(1, substr_count($second, '# BEGIN LARAVEL CLAUDE MIRROR'));

            $this->artisan('claude-mirror:server', ['target' => 'nginx', '--vhost' => true])
                ->expectsOutputToContain('fastcgi_buffering off;')
                ->assertExitCode(0);
        } finally {
            File::delete($tmpHtaccess);
        }
    }

    public function test_probe_tokens_command_verifies_stored_accounts(): void
    {
        $token = ClaudeMirrorToken::create([
            'name' => 'CLI Probe Account',
            'session_key' => 'sk-ant-sid01-cli-probe',
            'status' => 'cooldown',
            'cooldown_until' => now()->addMinutes(5),
            'last_error' => 'Old error',
        ]);

        $this->app->instance(ClaudeTransportInterface::class, new class implements ClaudeTransportInterface {
            public function send(string $method, string $url, array $options = []): TransportResponse
            {
                return new TransportResponse(200, ['Content-Type' => ['application/json']], json_encode([
                    ['uuid' => 'org-cli-pro', 'name' => 'Pro Workspace', 'capabilities' => ['chat', 'claude_pro']],
                ], JSON_THROW_ON_ERROR));
            }
        });

        $this->artisan('claude-mirror:tokens:probe', ['--id' => $token->id])
            ->expectsOutputToContain('OK (1 orgs)')
            ->assertExitCode(0);

        $fresh = $token->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertSame('org-cli-pro', $fresh->org_id);
        $this->assertSame('pro', $fresh->plan_type);
        $this->assertNull($fresh->last_error);
    }

    public function test_shared_hosting_setup_reuses_the_voice_key_and_keeps_it_out_of_templates(): void
    {
        $originalEnv = $this->app->environmentPath();
        $originalStorage = $this->app->storagePath();
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('claude-hosting-', true);
        $storage = $directory . '/storage';
        File::ensureDirectoryExists($directory);
        File::put($directory . '/.env', "APP_NAME=Existing\nCLAUDE_MIRROR_VOICE_RELAY_KEY=\n");
        $this->app->useEnvironmentPath($directory);
        $this->app->useStoragePath($storage);
        $relay = storage_path('app/claude-mirror/voice');
        $native = storage_path('app/claude-mirror/voice-apache');
        $caBundle = $directory . '/fixture-ca.pem';
        File::put($caBundle, 'fixture path for generated configuration');

        try {
            $setup = $this->app->make(SharedHostingSetup::class);
            $this->assertSame($relay, $setup->configure(true, 'https://claude.example.test', '18788'));
            $firstKeyFile = File::get($relay . '/relay.env');
            $env = File::get($directory . '/.env');
            $key = trim(explode('=', $firstKeyFile, 2)[1]);
            $this->assertSame('php_stream', config('claude-mirror.transport.driver'));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $key);
            $this->assertStringContainsString("CLAUDE_MIRROR_VOICE_RELAY_KEY={$key}", $env);
            $this->assertStringContainsString('APP_NAME=Existing', $env);
            $this->assertStringContainsString('import routes.caddy https://claude.example.test', File::get($relay . '/Caddyfile'));
            $this->assertStringContainsString('ws://127.0.0.1:18788/api/ws/voice/webrtc/', File::get($relay . '/apache-voice.conf'));
            foreach (['Caddyfile', 'routes.caddy', 'apache-voice.conf'] as $file) {
                $this->assertStringNotContainsString($key, File::get($relay . '/' . $file));
            }

            $setup->configure(true, 'https://claude.example.test', '18788');
            $this->assertSame($firstKeyFile, File::get($relay . '/relay.env'));
            $this->assertSame($env, File::get($directory . '/.env'));

            $this->assertSame($native, $setup->configure(true, 'https://claude.example.test', '', 'apache', 'account:group', $caBundle));
            $nativeConfig = File::get($native . '/apache-voice.conf');
            $this->assertStringContainsString('RewriteMap claude_voice_auth "prg:', $nativeConfig);
            $this->assertStringContainsString('account:group', $nativeConfig);
            $this->assertStringContainsString('SSLProxyVerify require', $nativeConfig);
            $this->assertStringContainsString('wss://claude.ai', $nativeConfig);
            $this->assertStringNotContainsString($key, $nativeConfig);
            $this->assertSame($key, json_decode(File::get($native . '/apache-voice.json'), true, flags: JSON_THROW_ON_ERROR)['key']);
            $this->assertSame($env, File::get($directory . '/.env'));
        } finally {
            $this->app->useEnvironmentPath($originalEnv);
            $this->app->useStoragePath($originalStorage);
            File::delete(array_map(fn (string $file) => $relay . '/' . $file, ['Caddyfile', 'routes.caddy', 'relay.env', 'apache-voice.conf']));
            File::delete(array_map(fn (string $file) => $native . '/' . $file, ['apache-voice.conf', 'apache-voice.json', 'apache-voice-map.php']));
            File::delete([$directory . '/.env', $caBundle]);
            foreach ([$relay, $native, dirname($relay), $storage . '/app', $storage, $directory] as $path) {
                if (is_dir($path)) {
                    rmdir($path);
                }
            }
        }
    }

    public function test_install_removes_zero_byte_favicon_but_preserves_custom_favicon(): void
    {
        $faviconPath = public_path('favicon.ico');
        File::ensureDirectoryExists(dirname($faviconPath));

        $hadOriginal = is_file($faviconPath);
        $originalBytes = $hadOriginal ? (string) File::get($faviconPath) : null;

        try {
            File::put($faviconPath, '');
            $this->artisan('claude-mirror:install')->assertExitCode(0);
            $this->assertFileDoesNotExist($faviconPath);

            File::put($faviconPath, 'custom-ico-bytes');
            $this->artisan('claude-mirror:install')->assertExitCode(0);
            $this->assertFileExists($faviconPath);
            $this->assertSame('custom-ico-bytes', (string) File::get($faviconPath));
        } finally {
            if ($hadOriginal && $originalBytes !== null) {
                File::put($faviconPath, $originalBytes);
            } elseif (is_file($faviconPath)) {
                @unlink($faviconPath);
            }
        }
    }
}
