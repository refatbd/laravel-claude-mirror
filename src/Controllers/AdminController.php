<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\ClaudeMirror;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorConversation;
use Refatbd\LaravelClaudeMirror\Models\ClaudeMirrorToken;
use Refatbd\LaravelClaudeMirror\Services\ClaudeClient;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenInputParser;
use Refatbd\LaravelClaudeMirror\Services\ClaudeTokenPoolManager;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Refatbd\LaravelClaudeMirror\Services\FailureTracker;
use Refatbd\LaravelClaudeMirror\Services\MirrorCache;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provides the Light-Mode /claude-mirror/admin control panel, admin_key login,
 * token verification/org-switching, dynamic runtime/Redis/server/CORS/rate-limit controls,
 * JSON diagnostics, and /claude-mirror/health.
 */
class AdminController extends Controller
{
    public const FLASH_COOKIE = 'claude_mirror_admin_flash';

    public function __construct(
        protected ClaudeTokenPoolManager $pool,
        protected ClaudeTokenInputParser $parser,
        protected ClaudeClient $client,
        protected DynamicConfigService $dynamicConfig,
        protected FailureTracker $failures,
        protected SecurityService $security,
        protected MirrorCache $cache
    ) {}

    public function health(): Response
    {
        $this->dynamicConfig->ensureApplied();
        $stats = $this->pool->getPoolStats();
        $cacheDiag = $this->cache->diagnostics();

        return response()->json([
            'ok' => true,
            'status' => $stats['active'] > 0 ? 'healthy' : 'ready',
            'configured' => $stats['active'] > 0,
            'version' => '2.0.0',
            'transport_driver' => (string) config('claude-mirror.transport.driver', 'guzzle'),
            'artifacts_mode' => (string) config('claude-mirror.artifacts.mode', 'subpath'),
            'redis_active' => $this->cache->isRedisActive(),
            'primary_org_id' => $this->pool->primaryOrgId(),
            'tokens' => $stats,
            'cache' => $cacheDiag,
            'runtime' => $this->dynamicConfig->publicState(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function diagnostics(Request $request): Response
    {
        $this->dynamicConfig->ensureApplied();
        $stats = $this->pool->getPoolStats();
        $cacheDiag = $this->cache->diagnostics();
        $dynState = $this->dynamicConfig->publicState();
        $basePath = $this->security->resolveBasePath($request);

        return response()->json([
            'schemaVersion' => '2026-12',
            'ok' => true,
            'version' => '2.0.0',
            'build' => [
                'package' => 'refatbd/laravel-claude-mirror',
                'version' => '2.0.0',
                'framework' => 'laravel',
                'php' => PHP_VERSION,
                'sapi' => PHP_SAPI,
            ],
            'cache' => $cacheDiag,
            'runtime' => [
                'php_version' => PHP_VERSION,
                'sapi' => PHP_SAPI,
                'server_software' => (string) ($request->server('SERVER_SOFTWARE') ?: ($_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI)),
                'configured_platform' => (string) config('claude-mirror.server.platform', 'auto'),
                'zlib_output_compression' => (bool) filter_var((string) ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN),
                'trust_proxies' => (bool) config('claude-mirror.server.trust_proxies', true),
                'https_detected' => $this->security->isSecureRequest($request),
                'resolved_origin' => $this->security->resolveOrigin($request),
                'resolved_base_path' => $basePath,
                'resolved_base_url' => $this->security->resolveBaseUrl($request),
                'transport_driver' => (string) config('claude-mirror.transport.driver', 'guzzle'),
                'artifacts_mode' => (string) config('claude-mirror.artifacts.mode', 'subpath'),
            ],
            'runtime_settings' => $dynState,
            'routes' => $this->routePaths($basePath),
            'pool' => $stats,
            'active_conversations' => ClaudeMirrorConversation::count(),
            'recentFailures' => $this->failures->recent(),
            'timestamp' => now()->toIso8601String(),
        ], 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public function showLogin(Request $request): Response
    {
        if ($this->security->authorizeAdmin($request)) {
            return redirect()->to($this->adminUrl());
        }

        $flash = $this->pullFlash($request);
        $html = $this->renderPhpView(__DIR__ . '/../../resources/views/admin-login.php', [
            'adminUrl' => $this->adminUrl(),
            'flash' => $flash,
        ]);

        $res = response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);

        if ($flash !== null) {
            $res->headers->clearCookie(self::FLASH_COOKIE, '/');
        }

        return $res;
    }

    public function login(Request $request): Response
    {
        $candidate = (string) $request->input('admin_key', '');
        if (!$this->security->matchesAdminKey($candidate)) {
            return response('Invalid Claude Mirror admin key.', 403, ['Cache-Control' => 'no-store']);
        }

        $res = redirect()->to($this->adminUrl());
        return $this->security->issueAdminCookieResponse($res, $request);
    }

    public function logout(): Response
    {
        return $this->security->clearAdminCookieResponse(redirect()->to($this->adminUrl('/login')));
    }

    public function index(Request $request): Response
    {
        $this->dynamicConfig->ensureApplied();
        $stats = $this->pool->getPoolStats();
        $tokens = ClaudeMirrorToken::orderBy('id')->get();
        $conversations = ClaudeMirrorConversation::orderByDesc('last_active_at')->orderByDesc('id')->take(25)->get();
        $recentFailures = $this->failures->recent();
        $flash = $this->pullFlash($request);

        $basePath = $this->security->resolveBasePath($request);
        $paths = $this->routePaths($basePath);
        $cacheDiag = $this->cache->diagnostics();
        $dynState = $this->dynamicConfig->publicState();
        $originUrl = $this->security->resolveOrigin($request);
        $baseUrl = $this->security->resolveBaseUrl($request);

        $html = $this->renderPhpView(__DIR__ . '/../../resources/views/admin.php', [
            'adminUrl' => $paths['admin'],
            'healthUrl' => $paths['health'],
            'navPaths' => $paths,
            'originUrl' => $originUrl,
            'baseUrl' => $baseUrl,
            'apiKeyMasked' => $this->security->maskedApiKey(),
            'stats' => $stats,
            'tokens' => $tokens,
            'conversations' => $conversations,
            'failures' => $recentFailures,
            'flash' => $flash,
            'config' => config('claude-mirror', []),
            'dynState' => $dynState,
            'cacheDiag' => $cacheDiag,
            'redisActive' => $this->cache->isRedisActive(),
            'isLocal' => app()->environment(['local', 'testing']),
            'hasAdminAuth' => $this->security->hasAdminKeyConfigured() || ClaudeMirror::resolveAdminAuthorizer() !== null,
            'serverSoftware' => (string) ($request->server('SERVER_SOFTWARE') ?: ($_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI)),
            'httpsDetected' => $this->security->isSecureRequest($request),
            'zlibCompression' => (bool) filter_var((string) ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN),
        ]);

        $res = response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);

        if ($flash !== null) {
            $res->headers->clearCookie(self::FLASH_COOKIE, '/');
        }

        return $this->security->attachControlCookie($res, $request);
    }

    public function storeToken(Request $request): Response
    {
        $rawInput = (string) $request->input('session_input', '');
        if (trim($rawInput) === '' && $request->hasFile('session_file')) {
            $uploaded = $request->file('session_file');
            if ($uploaded && $uploaded->isValid()) {
                $realPath = $uploaded->getRealPath();
                $rawInput = ($realPath !== false && is_file($realPath))
                    ? (string) file_get_contents($realPath)
                    : $uploaded->getContent();
            }
        }

        try {
            $parsed = $this->parser->parse($rawInput);
        } catch (\Throwable $e) {
            return $this->redirectWithFlash('error', $e->getMessage());
        }

        $cfClearance = trim((string) $request->input('cf_clearance', '')) ?: $parsed['cf_clearance'];
        $userAgent = trim((string) $request->input('user_agent', '')) ?: ($parsed['user_agent'] ?? null);
        $proxyUrl = trim((string) $request->input('proxy_url', '')) ?: null;
        $skipVerify = $request->boolean('skip_verify', false);

        $hash = hash('sha256', $parsed['session_key']);
        $existing = ClaudeMirrorToken::where('token_hash', $hash)->first();

        $orgId = $parsed['org_id'] ?: $existing?->org_id;
        $planType = $existing?->plan_type ?: 'free';
        $meta = is_array($existing?->account_meta) ? $existing->account_meta : [];
        $selectedOrgName = null;

        if (!$skipVerify) {
            try {
                $orgs = $this->client->fetchOrganizations($parsed['session_key'], $cfClearance, $userAgent, $proxyUrl);
                $matchedOrg = null;
                if ($parsed['org_id']) {
                    foreach ($orgs as $candidateOrg) {
                        if (is_array($candidateOrg) && ($candidateOrg['uuid'] ?? null) === $parsed['org_id']) {
                            $matchedOrg = $candidateOrg;
                            break;
                        }
                    }
                }
                $selected = $matchedOrg ?? $this->client->selectPreferredOrganization($orgs);
                if ($selected) {
                    $orgId = (string) ($selected['uuid'] ?? $orgId);
                    $planType = $this->client->inferPlanType($selected);
                    $selectedOrgName = !empty($selected['name']) && is_string($selected['name'])
                        ? trim($selected['name'])
                        : null;
                }
                $meta['organizations'] = $orgs;
            } catch (\Throwable $e) {
                $this->failures->record('token_verify_failed', null, $this->failures->classifyProtocolFailure($e), $e->getMessage());
                return $this->redirectWithFlash('error', 'Verification failed: ' . $this->failures->redactSecrets($e->getMessage()));
            }
        }

        $resolvedName = trim((string) $request->input('name', ''))
            ?: (($parsed['name'] ?? null) ?: ($existing?->name ?: ($selectedOrgName ?: 'Claude Account')));

        $token = ClaudeMirrorToken::updateOrCreate(
            ['token_hash' => $hash],
            [
                'name' => $resolvedName,
                'session_key' => $parsed['session_key'],
                'cf_clearance' => $cfClearance ?: $existing?->cf_clearance,
                'user_agent' => $userAgent ?: $existing?->user_agent,
                'proxy_url' => $proxyUrl ?: $existing?->proxy_url,
                'org_id' => $orgId,
                'plan_type' => $planType,
                'account_meta' => $meta,
                'status' => 'active',
                'consecutive_errors' => 0,
                'cooldown_until' => null,
                'last_error' => null,
            ]
        );

        return $this->redirectWithFlash('success', "Saved Claude account #{$token->id} (org: " . ($token->org_id ?: 'pending') . ", plan: {$token->plan_type}).");
    }

    public function testToken(int $id): Response
    {
        $token = ClaudeMirrorToken::find($id);
        if (!$token) {
            return $this->redirectWithFlash('error', 'Token not found.');
        }

        try {
            $orgs = $this->probeTokenAndApplyMeta($token);
            return $this->redirectWithFlash('success', "Token #{$token->id} verified OK (" . count($orgs) . ' orgs).');
        } catch (\Throwable $e) {
            $msg = $this->handleTokenProbeFailure($token, $e);
            return $this->redirectWithFlash('error', "Probe failed for #{$token->id}: {$msg}");
        }
    }

    public function updateToken(Request $request, int $id): Response
    {
        $token = ClaudeMirrorToken::find($id);
        if (!$token) {
            return $this->redirectWithFlash('error', 'Token not found.');
        }

        if ($request->has('name')) {
            $cleanName = trim(str_replace(["\r", "\n", "\0"], '', (string) $request->input('name', '')));
            if ($cleanName !== '') {
                $token->name = mb_substr($cleanName, 0, 120);
            }
        }

        if ($request->has('user_agent')) {
            $cleanUa = trim(str_replace(["\r", "\n", "\0"], '', (string) $request->input('user_agent', '')));
            $token->user_agent = $cleanUa !== '' ? mb_substr($cleanUa, 0, 512) : null;
        }

        $cfModified = false;
        if ($request->boolean('clear_cf_clearance', false)) {
            $token->cf_clearance = null;
            $cfModified = true;
        } elseif ($request->has('cf_clearance')) {
            $rawCf = str_replace(["\r", "\n", "\0"], '', (string) $request->input('cf_clearance', ''));
            $firstSegment = trim(explode(';', $rawCf, 2)[0]);
            $cleanCf = preg_replace('/^cf_clearance\s*=\s*/i', '', $firstSegment) ?? $firstSegment;
            $cleanCf = trim($cleanCf);
            if ($cleanCf !== '') {
                $token->cf_clearance = $cleanCf;
                $cfModified = true;
            }
        }

        if ($cfModified) {
            $this->cache->forget('cf_cookies:' . $token->id);
            $sk = trim((string) ($token->session_key ?? ''));
            if ($sk !== '') {
                $this->cache->forget('cf_cookies_sk:' . hash('sha256', $sk));
            }
        }

        if ($request->boolean('clear_proxy_url', false)) {
            $token->proxy_url = null;
        } elseif ($request->has('proxy_url')) {
            $cleanProxy = trim(str_replace(["\r", "\n", "\0"], '', (string) $request->input('proxy_url', '')));
            if ($cleanProxy !== '') {
                $parts = parse_url($cleanProxy);
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                if (!is_array($parts) || empty($parts['host']) || !in_array($scheme, ['http', 'https', 'socks4', 'socks5', 'socks5h'], true)) {
                    return $this->redirectWithFlash('error', 'Invalid proxy URL. Expected http://, https://, socks5://, etc.');
                }
                $token->proxy_url = $cleanProxy;
            }
        }

        $token->save();

        if ($request->boolean('verify_after_save', false)) {
            try {
                $orgs = $this->probeTokenAndApplyMeta($token);
                return $this->redirectWithFlash(
                    'success',
                    "Updated & verified #{$token->id} (" . count($orgs) . ' orgs · ' . ($token->cf_clearance ? 'cf_clearance set' : 'no cf_clearance') . ', ' . ($token->user_agent ? 'custom UA' : 'default UA') . ').'
                );
            } catch (\Throwable $e) {
                $msg = $this->handleTokenProbeFailure($token, $e);
                return $this->redirectWithFlash('error', "Updated settings for #{$token->id}, but verification failed: {$msg}");
            }
        }

        return $this->redirectWithFlash(
            'success',
            "Updated account #{$token->id} (" . ($token->cf_clearance ? 'cf_clearance set' : 'no cf_clearance') . ', ' . ($token->user_agent ? 'custom UA' : 'default UA') . ', ' . ($token->proxy_url ? 'custom proxy' : 'default proxy') . ').'
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function probeTokenAndApplyMeta(ClaudeMirrorToken $token): array
    {
        $orgs = $this->client->fetchOrganizations(
            (string) $token->session_key,
            $token->cf_clearance,
            $token->user_agent,
            $token->proxy_url
        );
        $preferred = $this->client->selectPreferredOrganization($orgs);
        $meta = $token->account_meta;
        $meta['organizations'] = $orgs;

        $token->account_meta = $meta;
        if (!$token->org_id && $preferred) {
            $token->org_id = (string) ($preferred['uuid'] ?? null);
        }
        if ($preferred) {
            $token->plan_type = $this->client->inferPlanType($preferred);
        }
        $token->status = 'active';
        $token->consecutive_errors = 0;
        $token->cooldown_until = null;
        $token->last_error = null;
        $token->save();

        return $orgs;
    }

    protected function handleTokenProbeFailure(ClaudeMirrorToken $token, \Throwable $e): string
    {
        $msg = $this->failures->redactSecrets($e->getMessage());
        $token->last_error = $msg;
        $token->status = 'cooldown';
        $token->cooldown_until = now()->addSeconds((int) config('claude-mirror.pool.cooldown_seconds', 60));
        $token->save();
        $this->failures->record('token_probe_failed', null, $this->failures->classifyProtocolFailure($e), $msg);

        return $msg;
    }

    public function switchOrg(Request $request, int $id): Response
    {
        $token = ClaudeMirrorToken::find($id);
        if (!$token) {
            return $this->redirectWithFlash('error', 'Token not found.');
        }

        $orgId = trim((string) $request->input('org_id', ''));
        if ($orgId === '' || preg_match('/^[A-Za-z0-9_-]{1,128}$/', $orgId) !== 1) {
            return $this->redirectWithFlash('error', 'Invalid organization UUID format.');
        }

        $token->org_id = $orgId;
        foreach (($token->account_meta['organizations'] ?? []) as $org) {
            if (is_array($org) && ($org['uuid'] ?? null) === $orgId) {
                $token->plan_type = $this->client->inferPlanType($org);
                break;
            }
        }
        $token->save();

        return $this->redirectWithFlash('success', "Switched active organization for #{$token->id} to {$orgId}.");
    }

    public function deleteToken(int $id): Response
    {
        $token = ClaudeMirrorToken::find($id);
        if ($token) {
            $token->delete();
        }

        return $this->redirectWithFlash('success', "Removed token #{$id}.");
    }

    public function resetCounters(): Response
    {
        $this->pool->resetCounters();
        return $this->redirectWithFlash('success', 'All token pool concurrency, error, and cooldown counters have been reset.');
    }

    public function saveSettings(Request $request): Response
    {
        $this->dynamicConfig->saveOverrides($request->all());
        return $this->redirectWithFlash('success', 'Runtime settings saved and applied.');
    }

    public function resetRuntime(): Response
    {
        $this->dynamicConfig->resetOverrides();
        return $this->redirectWithFlash('success', 'All database overrides cleared; running cleanly on .env / config defaults.');
    }

    public function testRedis(Request $request): Response
    {
        $this->dynamicConfig->ensureApplied();

        $override = [];
        if ($request->filled('redis_client')) {
            $override['client'] = (string) $request->input('redis_client');
        }
        if ($request->filled('redis_url')) {
            $override['url'] = (string) $request->input('redis_url');
        }
        if ($request->filled('redis_host')) {
            $override['host'] = (string) $request->input('redis_host');
        }
        if ($request->filled('redis_port')) {
            $override['port'] = (int) $request->input('redis_port');
        }
        if ($request->filled('redis_database')) {
            $override['database'] = (int) $request->input('redis_database');
        }
        if ($request->filled('redis_password')) {
            $override['password'] = (string) $request->input('redis_password');
        }

        $result = $this->cache->testRedisConnection($override !== [] ? $override : null);
        return response()->json($result, 200, ['Cache-Control' => 'no-store']);
    }

    public function clearFailures(): Response
    {
        $this->failures->clear();
        return $this->redirectWithFlash('success', 'Diagnostics log cleared.');
    }

    public function stats(): Response
    {
        return response()->json([
            'pool' => $this->pool->getPoolStats(),
            'cache' => $this->cache->diagnostics(),
            'failures' => $this->failures->recent(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function getSession(): Response
    {
        return response()->json([
            'pool' => $this->pool->getPoolStats(),
            'accounts' => ClaudeMirrorToken::orderBy('id')->get()->map(static fn (ClaudeMirrorToken $t): array => [
                'id' => $t->id,
                'name' => $t->name,
                'org_id' => $t->org_id,
                'plan_type' => $t->plan_type,
                'status' => $t->status,
                'active_requests' => $t->active_requests,
                'total_requests' => $t->total_requests,
                'consecutive_errors' => $t->consecutive_errors,
            ]),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function postSession(Request $request): Response
    {
        $rawInput = (string) ($request->input('session_input') ?? $request->input('session_key') ?? $request->input('cookie') ?? '');
        try {
            $parsed = $this->parser->parse($rawInput);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $hash = hash('sha256', $parsed['session_key']);
        $token = ClaudeMirrorToken::updateOrCreate(
            ['token_hash' => $hash],
            [
                'name' => trim((string) ($request->input('name') ?: ($parsed['name'] ?? 'Claude API Account'))),
                'session_key' => $parsed['session_key'],
                'cf_clearance' => $request->input('cf_clearance') ?: $parsed['cf_clearance'],
                'user_agent' => $request->input('user_agent') ?: ($parsed['user_agent'] ?? null),
                'org_id' => $request->input('org_id') ?: $parsed['org_id'],
                'status' => 'active',
                'consecutive_errors' => 0,
                'cooldown_until' => null,
                'last_error' => null,
            ]
        );

        return response()->json([
            'ok' => true,
            'id' => $token->id,
            'org_id' => $token->org_id,
            'status' => $token->status,
        ]);
    }

    public function deleteSession(Request $request): Response
    {
        $id = (int) $request->input('id', 0);
        if ($id <= 0) {
            return response()->json(['error' => 'Account `id` is required.'], 422);
        }

        ClaudeMirrorToken::whereKey($id)->delete();
        return response()->json(['ok' => true, 'deleted' => $id]);
    }

    public function getRuntimeSettings(): Response
    {
        return response()->json([
            'runtime' => $this->dynamicConfig->publicState(),
            'cache' => $this->cache->diagnostics(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function putRuntimeSettings(Request $request): Response
    {
        $this->dynamicConfig->saveOverrides($request->all());
        return response()->json([
            'ok' => true,
            'runtime' => $this->dynamicConfig->publicState(),
            'cache' => $this->cache->diagnostics(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function resetRuntimeSettings(): Response
    {
        $this->dynamicConfig->resetOverrides();
        return response()->json([
            'ok' => true,
            'runtime' => $this->dynamicConfig->publicState(),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * @return array<string, string>
     */
    protected function routePaths(string $basePath = ''): array
    {
        $sub = $basePath !== '' ? '/' . trim($basePath, '/') : '';
        $clean = static fn (string $val, string $fallback): string => '/' . (trim($val, '/') !== '' ? trim($val, '/') : $fallback);

        $docsRaw = trim((string) config('claude-mirror.routes.docs_prefix', 'claude-mirror'), '/');
        $docsBase = $docsRaw !== '' ? '/' . $docsRaw : '';
        $browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');

        return [
            'home' => $sub . ($browserPrefix !== '' ? '/' . $browserPrefix : '/'),
            'openai' => $sub . $clean((string) config('claude-mirror.routes.openai_prefix', 'v1'), 'v1'),
            'admin' => $sub . $clean((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), 'claude-mirror/admin'),
            'playground' => $sub . $clean((string) config('claude-mirror.routes.playground_prefix', 'claude-mirror/playground'), 'claude-mirror/playground'),
            'help' => $sub . $clean((string) config('claude-mirror.routes.help_prefix', 'claude-mirror/help'), 'claude-mirror/help'),
            'mirror_api' => $sub . $clean((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), 'claude-mirror/api'),
            'health' => $sub . $clean((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), 'claude-mirror/health'),
            'diagnostics' => $sub . $clean((string) config('claude-mirror.routes.diagnostics_path', 'claude-mirror/diagnostics'), 'claude-mirror/diagnostics'),
            'api_docs' => $sub . $docsBase . '/api-docs',
            'openapi' => $sub . $docsBase . '/openapi',
        ];
    }

    protected function adminUrl(string $suffix = ''): string
    {
        $base = '/' . trim((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), '/');
        return $suffix !== '' ? $base . '/' . ltrim($suffix, '/') : $base;
    }

    protected function redirectWithFlash(string $type, string $message): Response
    {
        $res = redirect()->to($this->adminUrl());
        $payload = json_encode(['type' => $type, 'message' => $message], JSON_UNESCAPED_SLASHES);
        $res->headers->setCookie(new Cookie(
            self::FLASH_COOKIE,
            base64_encode((string) $payload),
            now()->addMinutes(5)->getTimestamp(),
            '/',
            null,
            false,
            true,
            false,
            Cookie::SAMESITE_LAX
        ));

        return $res;
    }

    /**
     * @return array{type: string, message: string}|null
     */
    protected function pullFlash(Request $request): ?array
    {
        $raw = (string) $request->cookies->get(self::FLASH_COOKIE, '');
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode(base64_decode($raw, true) ?: '', true);
        if (!is_array($decoded) || !isset($decoded['type'], $decoded['message'])) {
            return null;
        }

        return [
            'type' => (string) $decoded['type'],
            'message' => (string) $decoded['message'],
        ];
    }

    /**
     * @param array<string, mixed> $vars
     */
    protected function renderPhpView(string $path, array $vars): string
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require $path;
        return (string) ob_get_clean();
    }
}
