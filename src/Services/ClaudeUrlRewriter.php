<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

/**
 * Rewrites upstream Claude.ai and ClaudeUserContent (Artifacts) HTTP, WebSocket,
 * and JSON-escaped URLs to the local Mirror origin and scrubs leaked session keys.
 */
class ClaudeUrlRewriter
{
    public function rewriteText(
        string $body,
        string $localOrigin,
        string $contentType = 'text/html',
        string $basePath = '',
        ?string $artifactMode = null,
        string $artifactMountPrefix = ''
    ): string {
        $origin = rtrim($localOrigin, '/');
        if ($origin === '' || $body === '') {
            return $this->scrubSecrets($body);
        }

        $mode = $artifactMode ?: (string) config('claude-mirror.artifacts.mode', 'subpath');
        $normalizedBase = $this->normalizeBasePath($basePath);
        $localRoot = $origin . $normalizedBase;
        $wsOrigin = preg_replace('/^http/i', 'ws', $origin) ?: $origin;

        $rewritten = $this->rewriteTelemetryHosts($body, $origin);
        $rewritten = $this->rewriteClaudeMainOrigin($rewritten, $origin, $localRoot, $wsOrigin, $normalizedBase);
        $rewritten = $this->rewriteArtifacts($rewritten, $origin, $mode);
        if ($artifactMountPrefix !== '') {
            $rewritten = $this->rewriteArtifactRootRelativePaths($rewritten, $artifactMountPrefix);
        }

        return $this->scrubSecrets($rewritten);
    }

    public static function scrubSecretTokens(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $clean = preg_replace('/sk-ant-sid[A-Za-z0-9_-]+/i', '[REDACTED]', $text) ?? $text;
        $clean = preg_replace('/sk-ant-api[A-Za-z0-9_-]+/i', '[REDACTED_API_KEY]', $clean) ?? $clean;
        $clean = preg_replace('/(cf_clearance\s*[=:]\s*)(?!\[REDACTED)[^\s;,"\'&]+/i', '$1[REDACTED_CF]', $clean) ?? $clean;
        $clean = preg_replace('/(sessionKey\s*[=:]\s*)(?!\[REDACTED)[^\s;,"\'&]+/i', '$1[REDACTED_SESSION_KEY]', $clean) ?? $clean;
        $clean = preg_replace('/(Bearer\s+)(?!\[REDACTED)[A-Za-z0-9._-]+/i', '$1[REDACTED_TOKEN]', $clean) ?? $clean;

        return $clean;
    }

    public function scrubSecrets(string $text): string
    {
        return self::scrubSecretTokens($text);
    }

    protected function normalizeBasePath(string $basePath): string
    {
        $trimmed = trim($basePath, '/');
        return $trimmed !== '' ? '/' . $trimmed : '';
    }

    protected function rewriteClaudeMainOrigin(
        string $body,
        string $origin,
        string $localRoot,
        string $wsOrigin,
        string $normalizedBase
    ): string {
        $escapedOrigin = str_replace('/', '\\/', $origin);
        $escapedRoot = str_replace('/', '\\/', $localRoot);
        $escapedWs = str_replace('/', '\\/', $wsOrigin);

        if ($normalizedBase !== '') {
            $body = preg_replace_callback(
                '#((?:\\\\?["\'])?allowedParentOrigins(?:\\\\?["\'])?\s*:\s*\[)([^\]]+)(\])#',
                static function (array $m) use ($origin, $escapedOrigin): string {
                    $inner = preg_replace('#https://(?:[a-z0-9-]+\.)*claude\.ai#i', $origin, $m[2]) ?? $m[2];
                    $inner = preg_replace('#https:\\\\/\\\\/(?:[a-z0-9-]+\.)*claude\.ai#i', $escapedOrigin, $inner) ?? $inner;
                    return $m[1] . $inner . $m[3];
                },
                $body
            ) ?? $body;
        }

        $body = preg_replace('#https://a\.claude\.ai#i', $origin . '/__claude_a', $body) ?? $body;
        $body = preg_replace('#https:\\\\/\\\\/a\.claude\.ai#i', $escapedOrigin . '\\/__claude_a', $body) ?? $body;

        $hostWithPort = (string) (parse_url($origin, PHP_URL_HOST) ?: '');
        $port = parse_url($origin, PHP_URL_PORT);
        if ($hostWithPort !== '' && $port !== null) {
            $hostWithPort .= ':' . $port;
        }
        if ($hostWithPort !== '') {
            $body = preg_replace_callback(
                '#(["\']?defaultParentOrigin["\']?\s*:\s*["\']|\\\\["\']defaultParentOrigin\\\\["\']\s*:\s*\\\\["\'])claude\.ai(["\']|\\\\["\'])#',
                static fn (array $m): string => $m[1] . $hostWithPort . $m[2],
                $body
            ) ?? $body;
        }

        $prefixMap = $this->upstreamToLocalPrefixMap();
        $body = preg_replace_callback(
            '#https://(?:[a-z0-9-]+\.)*claude\.ai/(api|edge-api|_next|assets|images|fonts|cdn)(?=/|\?|\#|"|\'|\\\\|\s|$)#i',
            static fn (array $m): string => $origin . '/' . ($prefixMap[strtolower($m[1])] ?? strtolower($m[1])),
            $body
        ) ?? $body;

        $body = preg_replace_callback(
            '#https:\\\\/\\\\/(?:[a-z0-9-]+\.)*claude\.ai\\\\/(api|edge-api|_next|assets|images|fonts|cdn)(?=\\\\/|\?|\#|"|\'|\\\\|\s|$)#i',
            static function (array $m) use ($escapedOrigin, $prefixMap): string {
                $localPrefix = $prefixMap[strtolower($m[1])] ?? strtolower($m[1]);
                return $escapedOrigin . '\\/' . str_replace('/', '\\/', $localPrefix);
            },
            $body
        ) ?? $body;

        $body = preg_replace('#https://(?:[a-z0-9-]+\.)*claude\.ai#i', $localRoot, $body) ?? $body;
        $body = preg_replace('#wss://(?:[a-z0-9-]+\.)*claude\.ai#i', $wsOrigin, $body) ?? $body;
        $body = preg_replace('#https:\\\\/\\\\/(?:[a-z0-9-]+\.)*claude\.ai#i', $escapedRoot, $body) ?? $body;
        $body = preg_replace('#wss:\\\\/\\\\/(?:[a-z0-9-]+\.)*claude\.ai#i', $escapedWs, $body) ?? $body;

        return $body;
    }

    protected function rewriteArtifacts(string $body, string $origin, string $mode): string
    {
        $ucPrefix = '/' . trim((string) config('claude-mirror.artifacts.usercontent_prefix', '__claude_usercontent'), '/');
        $framePrefix = '/' . trim((string) config('claude-mirror.artifacts.frame_prefix', '__claude_frame'), '/');
        $scheme = str_starts_with(strtolower($origin), 'https://') ? 'https://' : 'http://';

        if ($mode === 'subdomain') {
            $ucDomain = trim((string) config('claude-mirror.artifacts.usercontent_domain', ''));
            $frameDomain = trim((string) config('claude-mirror.artifacts.frame_domain', ''));
            $ucTarget = $ucDomain !== '' ? $scheme . $ucDomain : $origin . $ucPrefix;
            $frameBase = $frameDomain !== '' ? $frameDomain : null;
        } else {
            $ucTarget = $origin . $ucPrefix;
            $frameBase = null;
        }

        $escapedUcTarget = str_replace('/', '\\/', $ucTarget);

        if ($frameBase !== null) {
            $body = preg_replace(
                '#https://([a-z0-9-]+)\.frame\.claudeusercontent\.com#i',
                $scheme . '$1.' . $frameBase,
                $body
            ) ?? $body;
            $body = preg_replace(
                '#https:\\\\/\\\\/([a-z0-9-]+)\.frame\.claudeusercontent\.com#i',
                str_replace('/', '\\/', $scheme) . '$1.' . $frameBase,
                $body
            ) ?? $body;
        } else {
            $frameTarget = $origin . $framePrefix . '/$1';
            $escapedFrameTarget = str_replace('/', '\\/', $origin . $framePrefix) . '\\/$1';
            $body = preg_replace('#https://([a-z0-9-]+)\.frame\.claudeusercontent\.com#i', $frameTarget, $body) ?? $body;
            $body = preg_replace('#https:\\\\/\\\\/([a-z0-9-]+)\.frame\.claudeusercontent\.com#i', $escapedFrameTarget, $body) ?? $body;
        }

        $body = preg_replace('#https://(?:www\.)?claudeusercontent\.com#i', $ucTarget, $body) ?? $body;
        $body = preg_replace('#https:\\\\/\\\\/(?:www\.)?claudeusercontent\.com#i', $escapedUcTarget, $body) ?? $body;

        if ((bool) config('claude-mirror.browser.proxy_cdn_assets', false)) {
            $assetsProxyTarget = $origin . '/__claude_assets_proxy';
            $escapedAssetsProxyTarget = str_replace('/', '\\/', $assetsProxyTarget);
            $body = preg_replace('#https://assets-proxy\.anthropic\.com#i', $assetsProxyTarget, $body) ?? $body;
            $body = preg_replace('#https:\\\\/\\\\/assets-proxy\.anthropic\.com#i', $escapedAssetsProxyTarget, $body) ?? $body;
        }

        return $body;
    }

    protected function rewriteTelemetryHosts(string $body, string $origin): string
    {
        if (!config('claude-mirror.browser.block_telemetry', true)) {
            return $body;
        }

        $hosts = config('claude-mirror.browser.noop_telemetry_hosts', []);
        if (!is_array($hosts) || $hosts === []) {
            return $body;
        }

        foreach ($hosts as $host) {
            $clean = trim((string) $host);
            if ($clean === '') {
                continue;
            }
            $quoted = preg_quote($clean, '#');
            $body = preg_replace('#https://' . $quoted . '#i', $origin . '/__claude_noop', $body) ?? $body;
            $body = preg_replace('#https:\\\\/\\\\/' . $quoted . '#i', str_replace('/', '\\/', $origin . '/__claude_noop'), $body) ?? $body;
        }

        return $body;
    }

    /**
     * Prefix root-relative asset/lib/API URLs inside subpath-mounted artifact origins
     * (/__claude_usercontent, /__claude_frame/<id>, /__claude_a) so they do not hit main claude.ai.
     */
    protected function rewriteArtifactRootRelativePaths(string $body, string $mountPrefix): string
    {
        $mount = '/' . trim($mountPrefix, '/');
        if ($mount === '/') {
            return $body;
        }

        $escapedMount = str_replace('/', '\\/', $mount);
        $quotedMount = preg_quote(ltrim($mount, '/'), '#');
        $subPaths = '(?:_next|libs|cdn-cgi|favicon(?:-[0-9x]+)?\.(?:ico|svg|png)|api(?:\\\/|/)?(?:placeholder|convert-pdf)\b)';

        $body = preg_replace(
            '#(?<=["\'\(=])/(?!/' . '|' . $quotedMount . '(?:/|$))(' . $subPaths . ')#',
            $mount . '/$1',
            $body
        ) ?? $body;

        $body = preg_replace(
            '#(?<=["\'\(])\\\\/(?!\\\\/|' . str_replace('/', '\\\\/', $quotedMount) . '(?:\\\\/|$))(' . $subPaths . ')#',
            $escapedMount . '\\/$1',
            $body
        ) ?? $body;

        return $body;
    }

    /**
     * @return array<string, string>
     */
    protected function upstreamToLocalPrefixMap(): array
    {
        return [
            'api' => trim((string) config('claude-mirror.routes.api_prefix', 'api'), '/') ?: 'api',
            'edge-api' => trim((string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'), '/') ?: 'edge-api',
            '_next' => trim((string) config('claude-mirror.routes.next_prefix', '_next'), '/') ?: '_next',
            'assets' => trim((string) config('claude-mirror.routes.assets_prefix', 'assets'), '/') ?: 'assets',
            'images' => 'images',
            'fonts' => 'fonts',
            'cdn' => 'cdn',
        ];
    }
}
