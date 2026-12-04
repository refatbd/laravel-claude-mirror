<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Services;

/**
 * Strips restrictive upstream headers and injects the early runtime transport shim
 * into proxied Claude.ai HTML before React hydration executes.
 */
class ClaudeBrowserPatchManager
{
    public function __construct(
        protected ?ClaudeUrlRewriter $rewriter = null
    ) {
        $this->rewriter = $this->rewriter ?? new ClaudeUrlRewriter();
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, mixed>
     */
    public function cleanHeaders(array $headers, bool $allowIframe = false): array
    {
        $strip = [
            'content-security-policy',
            'content-security-policy-report-only',
            'x-content-security-policy',
            'cross-origin-embedder-policy',
            'cross-origin-opener-policy',
            'cross-origin-resource-policy',
            'strict-transport-security',
            'alt-svc',
            'content-encoding',
            'content-length',
            'transfer-encoding',
            'connection',
            'keep-alive',
            'set-cookie',
            'public-key-pins',
            'x-webkit-csp',
            'nel',
            'report-to',
            'reporting-endpoints',
        ];

        if ($allowIframe) {
            $strip[] = 'x-frame-options';
        }

        $cleaned = [];
        foreach ($headers as $key => $value) {
            if (!in_array(strtolower((string) $key), $strip, true)) {
                $cleaned[$key] = $value;
            }
        }

        return $cleaned;
    }

    public function patchHtml(
        string $html,
        string $localOrigin,
        string $basePath = '',
        ?string $artifactMode = null
    ): string {
        $html = preg_replace('#<script\s+data-claude-mirror-patch="early">[\s\S]*?</script>#i', '', $html) ?? $html;
        $html = preg_replace('/<meta\s+http-equiv=["\']Content-Security-Policy["\'][^>]*>/i', '', $html) ?? $html;

        if ($localOrigin !== '') {
            $html = $this->rewriter->rewriteText($html, $localOrigin, 'text/html', $basePath, $artifactMode);
        }

        $script = $this->buildEarlyPatchScript($localOrigin, $basePath, $artifactMode);

        if (preg_match('/<head[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            $pos = $matches[0][1] + strlen($matches[0][0]);
            return substr($html, 0, $pos) . "\n" . $script . "\n" . substr($html, $pos);
        }

        return $script . "\n" . $html;
    }

    protected function buildEarlyPatchScript(string $localOrigin, string $basePath = '', ?string $artifactMode = null): string
    {
        $normalizedBase = $basePath !== '' ? '/' . trim($basePath, '/') : '';
        if ($normalizedBase === '/') {
            $normalizedBase = '';
        }

        $mode = $artifactMode ?: (string) config('claude-mirror.artifacts.mode', 'subpath');
        $ucPrefix = '/' . trim((string) config('claude-mirror.artifacts.usercontent_prefix', '__claude_usercontent'), '/');
        $framePrefix = '/' . trim((string) config('claude-mirror.artifacts.frame_prefix', '__claude_frame'), '/');
        $ucDomain = trim((string) config('claude-mirror.artifacts.usercontent_domain', ''));
        $frameDomain = trim((string) config('claude-mirror.artifacts.frame_domain', ''));
        $apiPrefix = '/' . (trim((string) config('claude-mirror.routes.api_prefix', 'api'), '/') ?: 'api');
        $edgeApiPrefix = '/' . (trim((string) config('claude-mirror.routes.edge_api_prefix', 'edge-api'), '/') ?: 'edge-api');
        $nextPrefix = '/' . (trim((string) config('claude-mirror.routes.next_prefix', '_next'), '/') ?: '_next');
        $assetsPrefix = '/' . (trim((string) config('claude-mirror.routes.assets_prefix', 'assets'), '/') ?: 'assets');

        $jsonOrigin = json_encode(rtrim($localOrigin, '/'), JSON_UNESCAPED_SLASHES);
        $jsonBasePath = json_encode($normalizedBase, JSON_UNESCAPED_SLASHES);
        $jsonMode = json_encode($mode, JSON_UNESCAPED_SLASHES);
        $jsonUcPrefix = json_encode($ucPrefix, JSON_UNESCAPED_SLASHES);
        $jsonFramePrefix = json_encode($framePrefix, JSON_UNESCAPED_SLASHES);
        $jsonUcDomain = json_encode($ucDomain, JSON_UNESCAPED_SLASHES);
        $jsonFrameDomain = json_encode($frameDomain, JSON_UNESCAPED_SLASHES);
        $jsonNoopHosts = json_encode(array_values((array) config('claude-mirror.browser.noop_telemetry_hosts', [])), JSON_UNESCAPED_SLASHES);
        $jsonProxyCdn = json_encode((bool) config('claude-mirror.browser.proxy_cdn_assets', false));
        $jsonPrefixMap = json_encode([
            '/api' => $apiPrefix,
            '/edge-api' => $edgeApiPrefix,
            '/_next' => $nextPrefix,
            '/assets' => $assetsPrefix,
            '/images' => '/images',
            '/fonts' => '/fonts',
            '/cdn' => '/cdn',
        ], JSON_UNESCAPED_SLASHES);

        return <<<HTML
<script data-claude-mirror-patch="early">
(function(){
  try {
    var localOrigin = {$jsonOrigin} || window.location.origin;
    var basePath = {$jsonBasePath};
    var artifactMode = {$jsonMode};
    var ucPrefix = {$jsonUcPrefix};
    var framePrefix = {$jsonFramePrefix};
    var ucDomain = {$jsonUcDomain};
    var frameDomain = {$jsonFrameDomain};
    var noopHosts = {$jsonNoopHosts} || [];
    var proxyCdnAssets = {$jsonProxyCdn};
    var prefixMap = {$jsonPrefixMap} || {};
    var localWs = localOrigin.replace(/^http/i, 'ws');

    function mapRootPrefix(path) {
      for (var up in prefixMap) {
        if (!Object.prototype.hasOwnProperty.call(prefixMap, up)) continue;
        if (path === up || path.indexOf(up + '/') === 0 || path.indexOf(up + '?') === 0) {
          return prefixMap[up] + path.slice(up.length);
        }
      }
      return null;
    }

    function rewriteUrl(u, forceProxyCdn) {
      if (typeof u !== 'string') return u;
      try {
        var parsed = new URL(u, window.location.href);
        var host = parsed.hostname.toLowerCase();
        for (var i = 0; i < noopHosts.length; i++) {
          if (host === String(noopHosts[i]).toLowerCase()) {
            return localOrigin + '/__claude_noop';
          }
        }
        var frameMatch = host.match(/^([a-z0-9-]+)\.frame\.claudeusercontent\.com$/i);
        if (frameMatch) {
          if (artifactMode === 'subdomain' && frameDomain) {
            return parsed.protocol + '//' + frameMatch[1] + '.' + frameDomain + parsed.pathname + parsed.search + parsed.hash;
          }
          return localOrigin + framePrefix + '/' + frameMatch[1] + parsed.pathname + parsed.search + parsed.hash;
        }
        if (host === 'www.claudeusercontent.com' || host === 'claudeusercontent.com') {
          if (artifactMode === 'subdomain' && ucDomain) {
            return parsed.protocol + '//' + ucDomain + parsed.pathname + parsed.search + parsed.hash;
          }
          return localOrigin + ucPrefix + parsed.pathname + parsed.search + parsed.hash;
        }
        if (host === 'assets-proxy.anthropic.com') {
          if (proxyCdnAssets || forceProxyCdn) {
            return localOrigin + '/__claude_assets_proxy' + parsed.pathname + parsed.search + parsed.hash;
          }
          return u;
        }
        if (host === 'claude.ai' || host.endsWith('.claude.ai')) {
          var isWs = parsed.protocol === 'wss:' || parsed.protocol === 'ws:';
          var targetOrigin = isWs ? localWs : localOrigin;
          var p = parsed.pathname + parsed.search + parsed.hash;
          var mappedRoot = !isWs ? mapRootPrefix(p) : null;
          if (mappedRoot !== null) {
            return targetOrigin + mappedRoot;
          }
          if (!isWs && basePath) {
            return targetOrigin + basePath + p;
          }
          return targetOrigin + p;
        }
      } catch (_e) {}

      if (u.charAt(0) === '/' && u.charAt(1) !== '/') {
        var mappedRel = mapRootPrefix(u);
        if (mappedRel !== null) {
          return localOrigin + mappedRel;
        }
        if (basePath && u.indexOf(basePath + '/') !== 0 && u !== basePath && u.indexOf(basePath + '?') !== 0) {
          return basePath + u;
        }
      }
      return u;
    }

    function wrapFetch(delegate) {
      var wrapped = function(input, init) {
        try {
          if (typeof input === 'string') {
            input = rewriteUrl(input);
          } else if (input instanceof URL) {
            input = rewriteUrl(input.href);
          } else if (input && typeof input === 'object' && typeof input.url === 'string') {
            var rewritten = rewriteUrl(input.url);
            if (rewritten !== input.url) {
              var base = {
                method: input.method, headers: input.headers, mode: input.mode,
                credentials: input.credentials, cache: input.cache, redirect: input.redirect,
                referrer: input.referrer, referrerPolicy: input.referrerPolicy,
                integrity: input.integrity, keepalive: input.keepalive, signal: input.signal
              };
              if (input.method !== 'GET' && input.method !== 'HEAD') {
                return input.clone().arrayBuffer().then(function(buf) {
                  base.body = buf;
                  if (init) for (var k in init) base[k] = init[k];
                  return delegate.apply(window, [rewritten, base]);
                });
              }
              if (init) for (var k in init) base[k] = init[k];
              input = rewritten;
              init = base;
            }
          }
        } catch (_err) {}
        return delegate.apply(window, [input, init]);
      };
      try { Object.defineProperty(wrapped, '__claudeMirrorPatch', { value: true }); } catch (_e) {}
      return wrapped;
    }

    var currentFetch = window.fetch;
    if (typeof currentFetch === 'function') {
      var patchedFetch = wrapFetch(currentFetch);
      try {
        Object.defineProperty(window, 'fetch', {
          configurable: false,
          enumerable: true,
          get: function() { return patchedFetch; },
          set: function(next) {
            if (typeof next === 'function' && !next.__claudeMirrorPatch) {
              currentFetch = next;
              patchedFetch = wrapFetch(next);
            }
          }
        });
      } catch (_e) {
        window.fetch = patchedFetch;
      }
    }

    if (typeof XMLHttpRequest !== 'undefined' && XMLHttpRequest.prototype && XMLHttpRequest.prototype.open) {
      var origOpen = XMLHttpRequest.prototype.open;
      XMLHttpRequest.prototype.open = function(method, url) {
        var args = Array.prototype.slice.call(arguments);
        try { if (typeof url === 'string') args[1] = rewriteUrl(url); } catch (_e) {}
        return origOpen.apply(this, args);
      };
    }

    var OrigWorker = window.Worker;
    if (typeof OrigWorker === 'function') {
      window.Worker = function(url, opts) {
        try { url = rewriteUrl(String(url), true); } catch (_e) {}
        return opts !== undefined ? new OrigWorker(url, opts) : new OrigWorker(url);
      };
      window.Worker.prototype = OrigWorker.prototype;
    }

    if (navigator && typeof navigator.sendBeacon === 'function') {
      var origBeacon = navigator.sendBeacon.bind(navigator);
      navigator.sendBeacon = function(url, data) {
        try { if (typeof url === 'string') url = rewriteUrl(url); } catch (_e) {}
        return origBeacon(url, data);
      };
    }

    if (typeof window.WebSocket === 'function') {
      var OrigWS = window.WebSocket;
      window.WebSocket = function(url, protocols) {
        try {
          if (typeof url === 'string') url = rewriteUrl(url).replace(/^https:/i, 'wss:').replace(/^http:/i, 'ws:');
        } catch (_e) {}
        return protocols !== undefined ? new OrigWS(url, protocols) : new OrigWS(url);
      };
      window.WebSocket.prototype = OrigWS.prototype;
      window.WebSocket.CONNECTING = OrigWS.CONNECTING;
      window.WebSocket.OPEN = OrigWS.OPEN;
      window.WebSocket.CLOSING = OrigWS.CLOSING;
      window.WebSocket.CLOSED = OrigWS.CLOSED;
    }

    if (basePath && window.history) {
      ['pushState', 'replaceState'].forEach(function(fn) {
        var orig = window.history[fn];
        if (typeof orig === 'function') {
          window.history[fn] = function(state, title, url) {
            if (typeof url === 'string' && url.charAt(0) === '/' && url.charAt(1) !== '/' && url.indexOf(basePath + '/') !== 0 && url !== basePath) {
              url = basePath + url;
            }
            return orig.call(this, state, title, url);
          };
        }
      });
    }
  } catch (_e) {} finally {
    if (document.currentScript && document.currentScript.parentNode) {
      document.currentScript.parentNode.removeChild(document.currentScript);
    }
  }
})();
</script>
HTML;
    }
}
