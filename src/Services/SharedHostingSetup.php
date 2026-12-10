<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

class SharedHostingSetup
{
    public function configure(
        bool $voice,
        string $origin,
        string $port,
        string $relay = 'caddy',
        string $apacheAccount = '',
        string $apacheCaFile = '',
    ): ?string {
        if (!ini_get('allow_url_fopen') || !in_array('https', stream_get_wrappers(), true)) {
            throw new RuntimeException('Enable PHP HTTPS streams (OpenSSL and allow_url_fopen) on the hosting account.');
        }

        if ($voice) {
            $origin = rtrim($origin, '/');
            if (preg_match('#\A(?:https://[a-z0-9][a-z0-9.-]*|http://(?:127\.0\.0\.1|localhost))(?::[0-9]{1,5})?\z#i', $origin) !== 1
                || !filter_var($origin, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('APP_URL must contain the public HTTPS origin to set up voice.');
            }
            if (!in_array($relay, ['apache', 'caddy'], true)) {
                throw new InvalidArgumentException('Voice relay must be apache or caddy.');
            }
            if ($relay === 'caddy' && !filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]])) {
                throw new InvalidArgumentException('The voice relay port must be between 1024 and 65535.');
            }
            if ($relay === 'apache') {
                $apacheAccount = $this->apacheMapAccount($apacheAccount);
                $apacheCaFile = $this->apacheCaBundle($apacheCaFile);
            }
        }

        $envPath = app()->environmentFilePath();
        $contents = is_file($envPath) ? File::get($envPath) : '';
        $values = Dotenv::parse($contents);
        $adminKey = (string) (config('claude-mirror.admin.key') ?: ($values['CLAUDE_MIRROR_ADMIN_KEY'] ?? ''));
        $relayKey = (string) (config('claude-mirror.voice.relay_key') ?: ($values['CLAUDE_MIRROR_VOICE_RELAY_KEY'] ?? ''));
        $settings = [];
        if ($adminKey === '') {
            $settings['CLAUDE_MIRROR_ADMIN_KEY'] = bin2hex(random_bytes(32));
        }
        if ($voice) {
            $relayKey = $relayKey !== '' ? $relayKey : bin2hex(random_bytes(32));
            if (preg_match('/\A[A-Za-z0-9_-]{32,128}\z/', $relayKey) !== 1) {
                throw new InvalidArgumentException('The existing voice relay key must contain 32–128 letters, digits, underscores, or hyphens.');
            }
            if (!config('claude-mirror.voice.relay_key') && empty($values['CLAUDE_MIRROR_VOICE_RELAY_KEY'])) {
                $settings['CLAUDE_MIRROR_VOICE_RELAY_KEY'] = $relayKey;
            }
        }

        foreach ($settings as $name => $value) {
            $pattern = '/^[\t ]*(?:export[\t ]+)?' . $name . '[\t ]*=[\t ]*(?:#.*)?\r?$/m';
            if (preg_match($pattern, $contents) === 1) {
                $contents = preg_replace($pattern, "{$name}={$value}", $contents, 1);
            } else {
                $contents = rtrim($contents, "\r\n") . PHP_EOL . "{$name}={$value}" . PHP_EOL;
            }
        }
        if ($settings !== []) {
            File::replace($envPath, $contents, 0600);
        }

        app(DynamicConfigService::class)->saveOverrides(['transport_driver' => 'php_stream']);

        if (!$voice) {
            return null;
        }

        if ($relay === 'apache') {
            return $this->configureApacheVoice($origin, $relayKey, $apacheAccount, $apacheCaFile);
        }

        $directory = storage_path('app/claude-mirror/voice');
        File::ensureDirectoryExists($directory, 0700);
        $listen = "127.0.0.1:{$port}";
        File::replace($directory . '/relay.env', "CLAUDE_MIRROR_VOICE_RELAY_KEY={$relayKey}\n", 0600);
        File::replace($directory . '/routes.caddy', File::get(__DIR__ . '/../../deployment/claude-voice.caddy'), 0600);
        File::replace($directory . '/Caddyfile', <<<CADDY
{
    admin off
    persist_config off
    auto_https off
}
http://{$listen} {
    bind 127.0.0.1
    import routes.caddy {$origin}
    handle {
        respond 404
    }
}

CADDY, 0600);
        File::replace($directory . '/apache-voice.conf', <<<APACHE
# Include inside the public HTTPS virtual host before broader proxy rules.
ProxyPass "/api/ws/speech_to_text/voice_stream" "ws://{$listen}/api/ws/speech_to_text/voice_stream"
ProxyPass "/api/ws/voice/webrtc/" "ws://{$listen}/api/ws/voice/webrtc/"

APACHE, 0600);

        return $directory;
    }

    private function configureApacheVoice(string $origin, string $key, string $account, string $caFile): string
    {
        $directory = storage_path('app/claude-mirror/voice-apache');
        $script = $directory . '/apache-voice-map.php';
        File::ensureDirectoryExists($directory, 0700);
        $code = File::get(__DIR__ . '/../../deployment/apache-voice-map.php');
        if (!is_file($script) || File::get($script) !== $code) {
            File::replace($script, $code, 0600);
        }
        File::replace($directory . '/apache-voice.json', json_encode([
            'origin' => $origin,
            'key' => $key,
        ], JSON_THROW_ON_ERROR), 0600);
        File::replace($directory . '/apache-voice.conf', strtr(
            File::get(__DIR__ . '/../../deployment/apache-voice-native.conf'),
            [
                '__PHP_BINARY__' => $this->apachePath(PHP_BINARY),
                '__AUTH_SCRIPT__' => $this->apachePath($script),
                '__CA_BUNDLE__' => $this->apachePath($caFile),
                '__MAP_USER__' => $account !== '' ? ' ' . $account : '',
            ],
        ), 0600);

        return $directory;
    }

    private function apacheMapAccount(string $account): string
    {
        if (PHP_OS_FAMILY === 'Windows' && $account === '') {
            return '';
        }

        if ($account === '') {
            $user = get_current_user();
            $account = "{$user}:{$user}";
        }
        if (!preg_match('/\A[a-z_][a-z0-9_-]*:[a-z_][a-z0-9_-]*\z/i', $account)
            || str_starts_with(strtolower($account), 'root:')
            || str_ends_with(strtolower($account), ':root')) {
            throw new InvalidArgumentException('Set --apache-account to the unprivileged cPanel account and group (user:group).');
        }

        return $account;
    }

    private function apacheCaBundle(string $caFile): string
    {
        $candidates = $caFile !== '' ? [$caFile] : [
            (string) ini_get('openssl.cafile'),
            (string) ini_get('curl.cainfo'),
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/certs/ca-certificates.crt',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        throw new InvalidArgumentException('Set --apache-ca-file to the Apache host’s trusted CA bundle.');
    }

    private function apachePath(string $path): string
    {
        if ($path === '' || preg_match('/["\r\n]/', $path)) {
            throw new InvalidArgumentException('An Apache configuration path contains unsupported characters.');
        }

        return str_replace('\\', '/', $path);
    }
}
