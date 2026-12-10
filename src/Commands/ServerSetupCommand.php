<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;

/**
 * Generates universal reverse-proxy configurations (Apache, Webuzo, Nginx, LiteSpeed, Caddy,
 * FrankenPHP, Laravel Octane) and idempotently configures public/.htaccess for Bearer/SSE streaming.
 */
class ServerSetupCommand extends Command
{
    private const BLOCK_START = '# BEGIN LARAVEL CLAUDE MIRROR';
    private const BLOCK_END = '# END LARAVEL CLAUDE MIRROR';

    protected $signature = 'claude-mirror:server
        {target=auto : Web server target (auto, apache, webuzo, nginx, litespeed, openlitespeed, caddy, frankenphp, octane)}
        {--write : Idempotently update public/.htaccess with Authorization forwarding and unbuffered SSE rules}
        {--vhost : Print production VirtualHost / Server block / Caddyfile / Octane snippet}
        {--path= : Custom .htaccess path (defaults to public/.htaccess)}
        {--domain= : Server domain name (defaults to APP_URL host or claude.example.com)}
        {--root= : Public document root path (defaults to public_path())}
        {--php-version= : Target PHP version for FPM socket paths}
        {--socket= : Custom PHP-FPM Unix socket or host:port}
        {--host= : Bind host for Octane output (defaults to 127.0.0.1)}
        {--port= : Bind port for Octane output (defaults to 8000)}';

    protected $description = 'Configure web server rewrites, Authorization header forwarding, unbuffered SSE streaming, and Redis deployment templates';

    public function handle(MirrorCache $cache, DynamicConfigService $dynamicConfig): int
    {
        $dynamicConfig->ensureApplied();

        $rawTarget = strtolower(trim((string) $this->argument('target')));
        $target = $this->resolveTarget($rawTarget);
        $writeHtaccess = (bool) $this->option('write');
        $showVhost = (bool) $this->option('vhost');

        $this->info("Laravel Claude Mirror - Universal Server Setup (target: {$target})");

        if ($writeHtaccess) {
            if (in_array($target, ['apache', 'webuzo', 'litespeed', 'openlitespeed'], true)) {
                $htaccessPath = $this->resolveHtaccessPath();
                $this->writeHtaccessRules($htaccessPath);
            } else {
                $this->warn("Target '{$target}' does not use .htaccess. Printing configuration snippet instead.");
                $showVhost = true;
            }
        }

        if ($showVhost || !$writeHtaccess) {
            $this->printVhostTemplate($target);
        }

        $cacheDiag = $cache->diagnostics();
        $dynState = $dynamicConfig->publicState();
        $this->newLine();
        $this->line('<comment>Dynamic Environment Baseline:</comment>');
        $this->line("  CLAUDE_MIRROR_SERVER_PLATFORM={$target}");
        $this->line('  CLAUDE_MIRROR_TRUST_PROXIES=' . (($dynState['server']['trust_proxies'] ?? true) ? 'true' : 'false'));
        $this->line('  CLAUDE_MIRROR_REDIS_ENABLED=' . ($dynState['redis']['enabled'] ?? 'auto'));
        $this->line('  CLAUDE_MIRROR_TRANSPORT=' . ($dynState['transport']['driver'] ?? 'guzzle'));
        $this->line('  Redis Status: ' . (($cacheDiag['redis_active'] ?? false)
            ? '<info>ACTIVE</info>'
            : 'Fallback (' . ($cacheDiag['driver'] ?? 'array') . ')'));

        return self::SUCCESS;
    }

    protected function resolveTarget(string $raw): string
    {
        $valid = ['apache', 'webuzo', 'nginx', 'litespeed', 'openlitespeed', 'caddy', 'frankenphp', 'octane'];
        if (in_array($raw, $valid, true)) {
            return $raw;
        }

        $configured = strtolower(trim((string) config('claude-mirror.server.platform', 'auto')));
        if (in_array($configured, $valid, true)) {
            return $configured;
        }

        $soft = strtolower((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''));
        if (str_contains($soft, 'litespeed')) {
            return 'litespeed';
        }
        if (str_contains($soft, 'nginx')) {
            return 'nginx';
        }
        if (str_contains($soft, 'caddy')) {
            return 'caddy';
        }

        return 'apache';
    }

    protected function resolveHtaccessPath(): string
    {
        $custom = trim((string) ($this->option('path') ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return function_exists('public_path') ? public_path('.htaccess') : base_path('public/.htaccess');
    }

    protected function writeHtaccessRules(string $path): void
    {
        $dir = dirname($path);
        if (!File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        $block = implode("\n", [
            self::BLOCK_START,
            '<IfModule mod_rewrite.c>',
            '    RewriteEngine On',
            '    RewriteCond %{HTTP:Authorization} .',
            '    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
            '    RewriteCond %{HTTP:Authorization} .',
            '    RewriteRule .* - [E=REDIRECT_HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
            '</IfModule>',
            '<IfModule mod_setenvif.c>',
            '    SetEnvIfNoCase Request_URI "^/?(api|edge-api|v1|claude-mirror/api)/" no-gzip=1 no-brotli=1 claude_sse=1',
            '</IfModule>',
            '<IfModule mod_headers.c>',
            '    Header always set X-Accel-Buffering "no" env=claude_sse',
            '    Header always set X-LiteSpeed-Cache-Control "no-cache" env=claude_sse',
            '</IfModule>',
            self::BLOCK_END,
        ]);

        $existing = File::exists($path) ? (string) File::get($path) : '';
        $pattern = '/' . preg_quote(self::BLOCK_START, '/') . '.*?' . preg_quote(self::BLOCK_END, '/') . '/s';

        $existing = preg_replace($pattern, '', $existing) ?? $existing;
        $updated = $block . "\n\n" . ltrim($existing, "\r\n");

        File::put($path, $updated);
        $this->info("Updated .htaccess cleanly at: {$path}");
    }

    protected function printVhostTemplate(string $target): void
    {
        $domain = trim((string) ($this->option('domain') ?: parse_url((string) config('app.url', 'http://claude.example.com'), PHP_URL_HOST) ?: 'claude.example.com'));
        $root = trim((string) ($this->option('root') ?: (function_exists('public_path') ? public_path() : base_path('public'))));
        $phpVer = trim((string) ($this->option('php-version') ?: (PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)));
        $socket = trim((string) ($this->option('socket') ?: "unix:/run/php/php{$phpVer}-fpm.sock"));
        $host = trim((string) ($this->option('host') ?: '127.0.0.1'));
        $port = trim((string) ($this->option('port') ?: '8000'));

        $this->newLine();
        if ($target === 'nginx') {
            $this->line(<<<CONF
# Nginx Server Block for {$domain}
server {
    listen 80;
    server_name {$domain};
    root {$root};
    index index.php;
    client_max_body_size 50M;

    location ~ ^/(api|edge-api|v1)/ {
        gzip off;
        proxy_buffering off;
        fastcgi_buffering off;
        try_files \$uri \$uri/ /index.php?\$query_string;

        location ~ \.php\$ {
            include fastcgi_params;
            fastcgi_pass {$socket};
            fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
            fastcgi_buffering off;
            fastcgi_read_timeout 300s;
        }
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include fastcgi_params;
        fastcgi_pass {$socket};
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_read_timeout 300s;
    }
}
CONF);
            return;
        }

        if ($target === 'caddy' || $target === 'frankenphp') {
            $this->line(<<<CONF
# Caddy / FrankenPHP Block for {$domain}
{$domain} {
    root * {$root}
    encode zstd gzip
    php_fastcgi {$socket} {
        flush_interval -1
    }
    file_server
}
CONF);
            return;
        }

        if ($target === 'octane') {
            $this->line("php artisan octane:start --server=frankenphp --host={$host} --port={$port} --workers=4");
            return;
        }

        $this->line(<<<CONF
# Apache / Webuzo / LiteSpeed VirtualHost Snippet for {$domain}
<VirtualHost *:80>
    ServerName {$domain}
    DocumentRoot {$root}
    CGIPassAuth On
    SetEnv no-gzip 1
    <Directory {$root}>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
CONF);
    }
}
