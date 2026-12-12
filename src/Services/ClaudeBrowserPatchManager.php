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
        ?string $artifactMode = null,
        string $artifactMountPrefix = ''
    ): string {
        $html = preg_replace('#<script\s+data-claude-mirror-patch="early">[\s\S]*?</script>#i', '', $html) ?? $html;
        $html = preg_replace('/<meta\s+http-equiv=["\']Content-Security-Policy["\'][^>]*>/i', '', $html) ?? $html;
        $html = preg_replace('/\s+data-ion-no-sidebar=(["\'])visit\1/i', '', $html) ?? $html;
        $html = preg_replace('/\s+data-ion-default-route-hint-outcome=(["\'])no_cookie\1/i', '', $html) ?? $html;

        if ($localOrigin !== '') {
            $html = $this->rewriter->rewriteText($html, $localOrigin, 'text/html', $basePath, $artifactMode, $artifactMountPrefix);
        }

        $script = $this->buildEarlyPatchScript($localOrigin, $basePath, $artifactMode, $artifactMountPrefix);

        if (preg_match('/<head[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            $pos = $matches[0][1] + strlen($matches[0][0]);
            return substr($html, 0, $pos) . $script . substr($html, $pos);
        }

        return $script . $html;
    }

    protected function buildEarlyPatchScript(
        string $localOrigin,
        string $basePath = '',
        ?string $artifactMode = null,
        string $artifactMountPrefix = ''
    ): string {
        $normalizedBase = $basePath !== '' ? '/' . trim($basePath, '/') : '';
        if ($normalizedBase === '/') {
            $normalizedBase = '';
        }

        $normalizedMount = $artifactMountPrefix !== '' ? '/' . trim($artifactMountPrefix, '/') : '';
        if ($normalizedMount === '/') {
            $normalizedMount = '';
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
        $rawInternal = trim((string) config('claude-mirror.saas.internal_prefix', '/_unigpt'), '/');
        $internalPrefix = '/' . ($rawInternal !== '' ? $rawInternal : '_unigpt') . '/';

        $jsonOrigin = json_encode(rtrim($localOrigin, '/'), JSON_UNESCAPED_SLASHES);
        $jsonBasePath = json_encode($normalizedBase, JSON_UNESCAPED_SLASHES);
        $jsonArtifactMount = json_encode($normalizedMount, JSON_UNESCAPED_SLASHES);
        $jsonMode = json_encode($mode, JSON_UNESCAPED_SLASHES);
        $jsonUcPrefix = json_encode($ucPrefix, JSON_UNESCAPED_SLASHES);
        $jsonFramePrefix = json_encode($framePrefix, JSON_UNESCAPED_SLASHES);
        $jsonUcDomain = json_encode($ucDomain, JSON_UNESCAPED_SLASHES);
        $jsonFrameDomain = json_encode($frameDomain, JSON_UNESCAPED_SLASHES);
        $blockTelemetry = (bool) config('claude-mirror.browser.block_telemetry', true);
        $jsonBlockTelemetry = json_encode($blockTelemetry);
        $jsonInternalPrefix = json_encode($internalPrefix, JSON_UNESCAPED_SLASHES);
        $jsonNoopHosts = json_encode($blockTelemetry ? array_values((array) config('claude-mirror.browser.noop_telemetry_hosts', [])) : [], JSON_UNESCAPED_SLASHES);
        $jsonNoopPaths = json_encode($blockTelemetry ? array_values((array) config('claude-mirror.browser.noop_telemetry_paths', [])) : [], JSON_UNESCAPED_SLASHES);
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
    var artifactMount = {$jsonArtifactMount};
    var artifactMode = {$jsonMode};
    var ucPrefix = {$jsonUcPrefix};
    var framePrefix = {$jsonFramePrefix};
    var ucDomain = {$jsonUcDomain};
    var frameDomain = {$jsonFrameDomain};
    var blockTelemetry = {$jsonBlockTelemetry};
    var noopHosts = {$jsonNoopHosts} || [];
    var noopPaths = {$jsonNoopPaths} || [];
    var proxyCdnAssets = {$jsonProxyCdn};
    var internalPrefix = {$jsonInternalPrefix};
    var internalExact = internalPrefix.slice(0, -1);
    var prefixMap = {$jsonPrefixMap} || {};
    var localWs = localOrigin.replace(/^http/i, 'ws');

    if (artifactMount) {
      try { window.TURBOPACK_CHUNK_BASE_PATH = artifactMount + '/_next/'; } catch (_e) {}
      if (window.history && typeof window.history.replaceState === 'function') {
        try {
          var initPath = window.location.pathname;
          if (initPath === artifactMount || initPath.indexOf(artifactMount + '/') === 0) {
            var strippedPath = initPath.slice(artifactMount.length) || '/';
            window.history.replaceState(window.history.state, '', strippedPath + window.location.search + window.location.hash);
          }
        } catch (_he) {}
      }
    }

    if (!artifactMount && basePath && window.history && typeof window.history.replaceState === 'function') {
      try {
        var bInitPath = window.location.pathname;
        if (bInitPath === basePath || bInitPath.indexOf(basePath + '/') === 0) {
          var bStripped = bInitPath.slice(basePath.length) || '/';
          window.history.replaceState(window.history.state, '', bStripped + window.location.search + window.location.hash);
        }
      } catch (_be) {}
    }

    function mapRootPrefix(path) {
      for (var up in prefixMap) {
        if (!Object.prototype.hasOwnProperty.call(prefixMap, up)) continue;
        if (path === up || path.indexOf(up + '/') === 0 || path.indexOf(up + '?') === 0) {
          var mapped = prefixMap[up];
          if (basePath && mapped === up) {
            return null;
          }
          return mapped + path.slice(up.length);
        }
      }
      return null;
    }

    function isLocalNonWorkspacePath(pathname) {
      if (!pathname) return false;
      return pathname === '/_uniai' || pathname.indexOf('/_uniai/') === 0 ||
             pathname.indexOf('/__claude_') === 0 ||
             pathname === '/manifest.webmanifest' || pathname === '/sw.js' ||
             pathname === internalExact || pathname.indexOf(internalPrefix) === 0;
    }

    function isArtifactMountRootPath(p) {
      return p.indexOf('/_next/') === 0 || p.indexOf('/libs/') === 0 || p.indexOf('/api/') === 0 ||
             p.indexOf('/cdn-cgi/') === 0 || p.indexOf('/favicon') === 0;
    }

    function isNoopTelemetryPath(pathname) {
      if (!blockTelemetry || !pathname) return false;
      var norm = pathname;
      if (basePath && norm.indexOf(basePath + '/') === 0) {
        norm = norm.slice(basePath.length);
      }
      var customApi = prefixMap['/api'];
      if (customApi && customApi !== '/api' && (norm === customApi || norm.indexOf(customApi + '/') === 0)) {
        norm = '/api' + norm.slice(customApi.length);
      }
      for (var i = 0; i < noopPaths.length; i++) {
        var np = String(noopPaths[i] || '');
        if (!np) continue;
        if (norm === np || (np.charAt(np.length - 1) === '/' ? norm.indexOf(np) === 0 : (norm.indexOf(np + '/') === 0 || norm.indexOf(np + '?') === 0))) {
          return true;
        }
      }
      return false;
    }

    function rewriteUrl(u, forceProxyCdn) {
      if (typeof u !== 'string') return u;
      try {
        var parsed = new URL(u, window.location.href);
        var host = parsed.hostname.toLowerCase();
        var localHost = '';
        try { localHost = new URL(localOrigin).hostname.toLowerCase(); } catch (_lh) {}

        if (blockTelemetry) {
          for (var i = 0; i < noopHosts.length; i++) {
            if (host === String(noopHosts[i]).toLowerCase()) {
              return localOrigin + '/__claude_noop';
            }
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
        if (host === 'a.claude.ai') {
          return localOrigin + '/__claude_a' + parsed.pathname + parsed.search + parsed.hash;
        }
        if (host === 'assets-proxy.anthropic.com') {
          if (proxyCdnAssets || forceProxyCdn) {
            return localOrigin + '/__claude_assets_proxy' + parsed.pathname + parsed.search + parsed.hash;
          }
          return u;
        }
        if (host === 'claude.ai' || host.endsWith('.claude.ai')) {
          var isWs = parsed.protocol === 'wss:' || parsed.protocol === 'ws:';
          if (!isWs && isNoopTelemetryPath(parsed.pathname)) {
            return localOrigin + '/__claude_noop';
          }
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
        if (host === localHost && parsed.origin === localOrigin) {
          if (parsed.pathname === internalExact || parsed.pathname.indexOf(internalPrefix) === 0) {
            return u;
          }
          if (isNoopTelemetryPath(parsed.pathname)) {
            return localOrigin + '/__claude_noop';
          }
          if (artifactMount) {
            var lp = parsed.pathname + parsed.search + parsed.hash;
            if (lp.indexOf(artifactMount + '/') !== 0 && lp !== artifactMount && isArtifactMountRootPath(lp)) {
              return localOrigin + artifactMount + lp;
            }
          } else if (basePath) {
            var bp = parsed.pathname + parsed.search + parsed.hash;
            if (bp.indexOf(basePath + '/') !== 0 && bp !== basePath && bp.indexOf(basePath + '?') !== 0 && !isLocalNonWorkspacePath(parsed.pathname)) {
              var mappedLocal = mapRootPrefix(bp);
              if (mappedLocal !== null) {
                return localOrigin + mappedLocal;
              }
              return localOrigin + basePath + bp;
            }
          }
        }
      } catch (_e) {}

      if (u.charAt(0) === '/' && u.charAt(1) !== '/') {
        var relPathOnly = u.split('?')[0].split('#')[0];
        if (isLocalNonWorkspacePath(relPathOnly)) {
          return u;
        }
        if (isNoopTelemetryPath(relPathOnly)) {
          return localOrigin + '/__claude_noop';
        }
        if (artifactMount) {
          if (u.indexOf(artifactMount + '/') !== 0 && u !== artifactMount && isArtifactMountRootPath(u)) {
            return localOrigin + artifactMount + u;
          }
          return u;
        }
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

    function rewriteOriginTarget(originStr) {
      if (typeof originStr !== 'string' || originStr === '*' || originStr === '/') return originStr;
      try {
        var p = new URL(originStr, window.location.href);
        var h = p.hostname.toLowerCase();
        var fm = h.match(/^([a-z0-9-]+)\.frame\.claudeusercontent\.com$/i);
        if (fm) {
          return (artifactMode === 'subdomain' && frameDomain)
            ? (p.protocol + '//' + fm[1] + '.' + frameDomain)
            : localOrigin;
        }
        if (h === 'www.claudeusercontent.com' || h === 'claudeusercontent.com') {
          return (artifactMode === 'subdomain' && ucDomain)
            ? (p.protocol + '//' + ucDomain)
            : localOrigin;
        }
        if (h === 'a.claude.ai' || h === 'claude.ai' || h.endsWith('.claude.ai')) {
          return localOrigin;
        }
      } catch (_e) {}
      return originStr;
    }

    var iframeOrigOriginMap = typeof WeakMap === 'function' ? new WeakMap() : null;
    var windowOrigOriginMap = typeof WeakMap === 'function' ? new WeakMap() : null;

    function detectProxiedUpstreamOrigin(rawUrl) {
      if (typeof rawUrl !== 'string' || !rawUrl) return null;
      try {
        var u = new URL(rawUrl, window.location.href);
        var h = u.hostname.toLowerCase();
        if (h === 'www.claudeusercontent.com' || h === 'claudeusercontent.com' ||
            h.endsWith('.frame.claudeusercontent.com') || h === 'a.claude.ai') {
          return u.origin;
        }
      } catch (_e) {}
      return null;
    }

    function wrapPostMessageOnWin(win) {
      if (!win || win === window) return;
      try {
        var origPm = win.postMessage;
        if (typeof origPm !== 'function' || origPm.__claudeMirrorPm) return;
        var wrappedPm = function(message, targetOriginOrOpts, transfer) {
          if (typeof targetOriginOrOpts === 'string') {
            targetOriginOrOpts = rewriteOriginTarget(targetOriginOrOpts);
          } else if (targetOriginOrOpts && typeof targetOriginOrOpts === 'object' && typeof targetOriginOrOpts.targetOrigin === 'string') {
            var nextOpts = {};
            for (var k in targetOriginOrOpts) {
              if (Object.prototype.hasOwnProperty.call(targetOriginOrOpts, k)) {
                nextOpts[k] = targetOriginOrOpts[k];
              }
            }
            nextOpts.targetOrigin = rewriteOriginTarget(targetOriginOrOpts.targetOrigin);
            targetOriginOrOpts = nextOpts;
          }
          return transfer !== undefined
            ? origPm.call(this, message, targetOriginOrOpts, transfer)
            : origPm.call(this, message, targetOriginOrOpts);
        };
        try { Object.defineProperty(wrappedPm, '__claudeMirrorPm', { value: true }); } catch (_e) {}
        win.postMessage = wrappedPm;
      } catch (_e) {}
    }

    function syncIframeWindowBinding(frame) {
      if (!frame) return;
      try {
        var cw = origContentWinDesc && origContentWinDesc.get ? origContentWinDesc.get.call(frame) : frame.contentWindow;
        if (!cw || cw === window) return;
        wrapPostMessageOnWin(cw);
        if (iframeOrigOriginMap && windowOrigOriginMap) {
          var tracked = iframeOrigOriginMap.get(frame);
          if (tracked) windowOrigOriginMap.set(cw, tracked);
        }
      } catch (_e) {}
    }

    function rewriteIframeSrcElement(el, rawVal) {
      if (!el || typeof rawVal !== 'string') return rawVal;
      var origUp = detectProxiedUpstreamOrigin(rawVal);
      if (origUp && iframeOrigOriginMap) {
        iframeOrigOriginMap.set(el, origUp);
        if (!el.__claudeLoadBound) {
          el.__claudeLoadBound = true;
          try { el.addEventListener('load', function() { syncIframeWindowBinding(el); }); } catch (_e) {}
        }
      }
      return rewriteUrl(rawVal);
    }

    var origContentWinDesc = null;
    if (typeof HTMLIFrameElement !== 'undefined' && HTMLIFrameElement.prototype) {
      origContentWinDesc = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'contentWindow');
      if (origContentWinDesc && origContentWinDesc.configurable && origContentWinDesc.get) {
        try {
          Object.defineProperty(HTMLIFrameElement.prototype, 'contentWindow', {
            configurable: true,
            enumerable: origContentWinDesc.enumerable,
            get: function() {
              var cw = origContentWinDesc.get.call(this);
              if (cw && cw !== window) {
                wrapPostMessageOnWin(cw);
                if (iframeOrigOriginMap && windowOrigOriginMap) {
                  var tracked = iframeOrigOriginMap.get(this);
                  if (tracked) windowOrigOriginMap.set(cw, tracked);
                }
              }
              return cw;
            }
          });
        } catch (_e) {}
      }

      var origIframeSrcDesc = Object.getOwnPropertyDescriptor(HTMLIFrameElement.prototype, 'src');
      if (origIframeSrcDesc && origIframeSrcDesc.configurable && origIframeSrcDesc.set) {
        try {
          Object.defineProperty(HTMLIFrameElement.prototype, 'src', {
            configurable: true,
            enumerable: origIframeSrcDesc.enumerable,
            get: origIframeSrcDesc.get,
            set: function(val) {
              var next = rewriteIframeSrcElement(this, String(val));
              return origIframeSrcDesc.set.call(this, next);
            }
          });
        } catch (_e) {}
      }
    }

    if (typeof Element !== 'undefined' && Element.prototype && Element.prototype.setAttribute) {
      var origSetAttr = Element.prototype.setAttribute;
      Element.prototype.setAttribute = function(name, value) {
        try {
          if (this && typeof value === 'string') {
            var attrLower = String(name).toLowerCase();
            if (this.tagName === 'IFRAME' && attrLower === 'src') {
              value = rewriteIframeSrcElement(this, value);
            } else if (artifactMount && ((this.tagName === 'SCRIPT' && attrLower === 'src') || (this.tagName === 'LINK' && attrLower === 'href'))) {
              value = rewriteUrl(value);
            }
          }
        } catch (_e) {}
        return origSetAttr.call(this, name, value);
      };
    }

    if (artifactMount) {
      try {
        if (typeof HTMLScriptElement !== 'undefined' && HTMLScriptElement.prototype) {
          var origScriptSrc = Object.getOwnPropertyDescriptor(HTMLScriptElement.prototype, 'src');
          if (origScriptSrc && origScriptSrc.configurable && origScriptSrc.set) {
            Object.defineProperty(HTMLScriptElement.prototype, 'src', {
              configurable: true,
              enumerable: origScriptSrc.enumerable,
              get: origScriptSrc.get,
              set: function(val) { return origScriptSrc.set.call(this, rewriteUrl(String(val))); }
            });
          }
        }
        if (typeof HTMLLinkElement !== 'undefined' && HTMLLinkElement.prototype) {
          var origLinkHref = Object.getOwnPropertyDescriptor(HTMLLinkElement.prototype, 'href');
          if (origLinkHref && origLinkHref.configurable && origLinkHref.set) {
            Object.defineProperty(HTMLLinkElement.prototype, 'href', {
              configurable: true,
              enumerable: origLinkHref.enumerable,
              get: origLinkHref.get,
              set: function(val) { return origLinkHref.set.call(this, rewriteUrl(String(val))); }
            });
          }
        }
      } catch (_se) {}
    }

    if (typeof MutationObserver === 'function' && document && document.documentElement) {
      try {
        var patchNodeIframes = function(node) {
          if (!node || node.nodeType !== 1) return;
          if (node.tagName === 'IFRAME') {
            var cur = node.getAttribute('src');
            if (cur) {
              var next = rewriteIframeSrcElement(node, cur);
              if (next !== cur) origSetAttr.call(node, 'src', next);
            }
          }
          if (node.querySelectorAll) {
            var nested = node.querySelectorAll('iframe[src]');
            for (var j = 0; j < nested.length; j++) {
              var nCur = nested[j].getAttribute('src');
              if (nCur) {
                var nNext = rewriteIframeSrcElement(nested[j], nCur);
                if (nNext !== nCur) origSetAttr.call(nested[j], 'src', nNext);
              }
            }
          }
        };
        var mo = new MutationObserver(function(muts) {
          for (var i = 0; i < muts.length; i++) {
            var m = muts[i];
            if (m.type === 'attributes' && m.target && m.target.tagName === 'IFRAME') {
              patchNodeIframes(m.target);
            } else if (m.addedNodes) {
              for (var k = 0; k < m.addedNodes.length; k++) {
                patchNodeIframes(m.addedNodes[k]);
              }
            }
          }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['src'] });
      } catch (_e) {}
    }

    if (!proxyCdnAssets && artifactMode === 'subpath' && typeof MessageEvent !== 'undefined' && MessageEvent.prototype) {
      var origMsgOriginDesc = Object.getOwnPropertyDescriptor(MessageEvent.prototype, 'origin');
      if (origMsgOriginDesc && origMsgOriginDesc.configurable && origMsgOriginDesc.get) {
        try {
          Object.defineProperty(MessageEvent.prototype, 'origin', {
            configurable: true,
            enumerable: origMsgOriginDesc.enumerable,
            get: function() {
              var realOrigin = origMsgOriginDesc.get.call(this);
              try {
                if (realOrigin === localOrigin && this.source && this.source !== window) {
                  var mapped = windowOrigOriginMap ? windowOrigOriginMap.get(this.source) : null;
                  if (!mapped && iframeOrigOriginMap && document && document.querySelectorAll) {
                    var frames = document.querySelectorAll('iframe');
                    for (var f = 0; f < frames.length; f++) {
                      try {
                        var fw = origContentWinDesc && origContentWinDesc.get ? origContentWinDesc.get.call(frames[f]) : frames[f].contentWindow;
                        if (fw === this.source) {
                          mapped = iframeOrigOriginMap.get(frames[f]) || null;
                          if (mapped && windowOrigOriginMap) windowOrigOriginMap.set(fw, mapped);
                          break;
                        }
                      } catch (_fe) {}
                    }
                  }
                  if (mapped) return mapped;
                }
              } catch (_me) {}
              return realOrigin;
            }
          });
        } catch (_e) {}
      }
    }

    function bytesToBase64(bytes) {
      var bin = '';
      var chunk = 0x8000;
      for (var i = 0; i < bytes.length; i += chunk) {
        bin += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
      }
      return btoa(bin);
    }

    function tunnelProtoInit(initObj) {
      if (!initObj || !initObj.headers) return null;
      var hdrs = new Headers(initObj.headers);
      var ct = hdrs.get('content-type') || '';
      if (!/^application\/(?:connect\+)?proto\b/i.test(ct)) return null;
      hdrs.set('X-Claude-Upstream-Content-Type', ct);
      hdrs.set('Content-Type', 'application/json');
      var nextInit = {};
      for (var k in initObj) nextInit[k] = initObj[k];
      nextInit.headers = hdrs;
      var b = initObj.body;
      if (b == null || b === '') {
        nextInit.body = '{"__claude_b64":""}';
        return nextInit;
      }
      if (b instanceof ArrayBuffer) {
        nextInit.body = JSON.stringify({ __claude_b64: bytesToBase64(new Uint8Array(b)) });
        return nextInit;
      }
      if (ArrayBuffer.isView(b)) {
        nextInit.body = JSON.stringify({ __claude_b64: bytesToBase64(new Uint8Array(b.buffer, b.byteOffset, b.byteLength)) });
        return nextInit;
      }
      if (typeof b === 'string') {
        var enc = new TextEncoder().encode(b);
        nextInit.body = JSON.stringify({ __claude_b64: bytesToBase64(enc) });
        return nextInit;
      }
      if (typeof Blob !== 'undefined' && b instanceof Blob) {
        return b.arrayBuffer().then(function(buf) {
          nextInit.body = JSON.stringify({ __claude_b64: bytesToBase64(new Uint8Array(buf)) });
          return nextInit;
        });
      }
      return null;
    }

    var lastDiagAt = 0;
    function reportClientDiag(delegate, reqUrl, status, ct, kind) {
      try {
        var now = Date.now();
        if (now - lastDiagAt < 10000) return;
        if (!reqUrl || reqUrl.indexOf('/__claude_diag') !== -1 || reqUrl.indexOf('/__claude_noop') !== -1) return;
        lastDiagAt = now;
        delegate.apply(window, [localOrigin + '/__claude_diag', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({ status: status, url: String(reqUrl).slice(0, 180), contentType: ct, kind: kind })
        }]).catch(function() {});
      } catch (_de) {}
    }

    function wrapFetch(delegate) {
      var wrapped = function(input, init) {
        var targetUrl = '';
        try {
          if (typeof input === 'string') {
            input = rewriteUrl(input);
            targetUrl = input;
          } else if (input instanceof URL) {
            input = rewriteUrl(input.href);
            targetUrl = input;
          } else if (input && typeof input === 'object' && typeof input.url === 'string') {
            var rewritten = rewriteUrl(input.url);
            targetUrl = rewritten;
            var reqCt = input.headers ? (input.headers.get('content-type') || '') : '';
            if (rewritten !== input.url || /^application\/(?:connect\+)?proto\b/i.test(reqCt)) {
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
                  var tun = tunnelProtoInit(base);
                  if (tun && typeof tun.then === 'function') {
                    return tun.then(function(resolved) { return delegate.apply(window, [rewritten, resolved]); });
                  }
                  return delegate.apply(window, [rewritten, tun || base]);
                });
              }
              if (init) for (var k in init) base[k] = init[k];
              input = rewritten;
              init = base;
            }
          }
          var tunned = tunnelProtoInit(init);
          if (tunned) {
            if (typeof tunned.then === 'function') {
              return tunned.then(function(resolved) { return delegate.apply(window, [input, resolved]); });
            }
            init = tunned;
          }
        } catch (_err) {}
        var p = delegate.apply(window, [input, init]);
        try {
          if (p && typeof p.then === 'function' && targetUrl && /\/(?:claudeai-rpc|v1|api|edge-api)\//.test(targetUrl)) {
            return p.then(function(res) {
              try {
                if (res && (res.status === 403 || res.status >= 500)) {
                  var rct = (res.headers && res.headers.get('content-type')) || '';
                  if (res.status >= 500 || rct.indexOf('text/html') !== -1) {
                    reportClientDiag(delegate, targetUrl, res.status, rct, res.status === 403 ? 'waf_html_block' : 'upstream_http');
                  }
                }
              } catch (_re) {}
              return res;
            });
          }
        } catch (_pe) {}
        return p;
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

    // Note: Keep window.location.pathname without basePath for Claude's Next.js App Router
    // so usePathname() sees /new and /chat/... instead of /w/{slug}/...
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
