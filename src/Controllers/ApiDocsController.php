<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * Generates an OpenAPI 3.1.0 specification and serves the offline Swagger UI (/claude-mirror/api-docs).
 */
class ApiDocsController extends Controller
{
    public function __construct(
        protected SecurityService $security
    ) {}

    public function openapi(Request $request): Response
    {
        $format = strtolower((string) $request->query('format', 'json'));
        if (!in_array($format, ['json', 'yaml'], true)) {
            return response()->json([
                'error' => [
                    'message' => "Unsupported format '{$format}'. Supported values are 'json' and 'yaml'.",
                    'type' => 'invalid_request_error',
                    'code' => 'invalid_format',
                ],
            ], 400);
        }

        $doc = $this->buildOpenApiDocument($this->security->resolveBaseUrl($request));

        if ($format === 'yaml') {
            $yaml = class_exists(Yaml::class)
                ? Yaml::dump($doc, 10, 2)
                : json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            return response((string) $yaml, 200, [
                'Content-Type' => 'application/yaml; charset=utf-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->json($doc, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    public function ui(Request $request): Response
    {
        $basePath = rtrim($this->security->resolveBasePath($request), '/');
        $sub = $basePath !== '' ? $basePath : '';
        $clean = static fn (string $val, string $fallback): string => '/' . (trim($val, '/') !== '' ? trim($val, '/') : $fallback);

        $docsRaw = trim((string) config('claude-mirror.routes.docs_prefix', 'claude-mirror'), '/');
        $docsBase = $sub . ($docsRaw !== '' ? '/' . $docsRaw : '');
        $browserPrefix = trim((string) config('claude-mirror.routes.browser_prefix', ''), '/');

        $navPaths = [
            'home' => $sub . ($browserPrefix !== '' ? '/' . $browserPrefix : '/'),
            'playground' => $sub . $clean((string) config('claude-mirror.routes.playground_prefix', 'claude-mirror/playground'), 'claude-mirror/playground'),
            'api_docs' => $docsBase . '/api-docs',
            'admin' => $sub . $clean((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), 'claude-mirror/admin'),
            'help' => $sub . $clean((string) config('claude-mirror.routes.help_prefix', 'claude-mirror/help'), 'claude-mirror/help'),
        ];

        $openApiJson = json_encode($docsBase . '/openapi', JSON_UNESCAPED_SLASHES);
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        ob_start();
        $activeMenu = 'docs';
        $navBadge = 'OpenAPI 3.1';
        $extraRightHtml = '';
        require __DIR__ . '/../../resources/views/partials/nav.php';
        $navHtml = (string) ob_get_clean();

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="color-scheme" content="light" />
    <title>Laravel Claude Mirror API Docs</title>
    <link rel="stylesheet" type="text/css" href="{$e($docsBase)}/api-docs/swagger-ui.css" />
    <link rel="stylesheet" type="text/css" href="{$e($docsBase)}/api-docs/index.css" />
    <link rel="icon" type="image/png" href="{$e($docsBase)}/api-docs/favicon-32x32.png" sizes="32x32" />
    <style>
      html, body { color-scheme: light; background: #f8fafc; color: #0f172a; margin: 0; }
      .swagger-ui .topbar { display: none; }
      .swagger-ui .highlight-code > .microlight,
      .swagger-ui pre.microlight { background: #f8fafc !important; color: #0f172a !important; border: 1px solid #e2e8f0 !important; border-radius: 8px; }
      .swagger-ui .microlight span { color: #0f172a !important; }
    </style>
  </head>
  <body>
    {$navHtml}
    <div id="swagger-ui"></div>
    <script src="{$e($docsBase)}/api-docs/swagger-ui-bundle.js" charset="UTF-8"></script>
    <script src="{$e($docsBase)}/api-docs/swagger-ui-standalone-preset.js" charset="UTF-8"></script>
    <script>
      window.onload = function () {
        window.ui = SwaggerUIBundle({
          url: {$openApiJson},
          dom_id: '#swagger-ui',
          deepLinking: true,
          presets: [
            SwaggerUIBundle.presets.apis,
            SwaggerUIStandalonePreset
          ],
          plugins: [
            SwaggerUIBundle.plugins.DownloadUrl
          ],
          layout: 'StandaloneLayout'
        });
      };
    </script>
  </body>
</html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function asset(string $file): Response
    {
        $baseDir = realpath(__DIR__ . '/../../resources/web/swagger-ui');
        $target = realpath($baseDir . '/' . basename($file));

        if (!$baseDir || !$target || !str_starts_with($target, $baseDir) || !is_file($target)) {
            return response('Swagger UI asset not found.', 404);
        }

        $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'json' => 'application/json',
            'html' => 'text/html; charset=utf-8',
            default => 'application/octet-stream',
        };

        return response((string) file_get_contents($target), 200, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildOpenApiDocument(string $serverUrl): array
    {
        $openaiPrefix = '/' . trim((string) config('claude-mirror.routes.openai_prefix', 'v1'), '/');
        $mirrorApiPrefix = '/' . trim((string) config('claude-mirror.routes.mirror_api_prefix', 'claude-mirror/api'), '/');
        $healthPath = '/' . trim((string) config('claude-mirror.routes.health_path', 'claude-mirror/health'), '/');
        $diagPath = '/' . trim((string) config('claude-mirror.routes.diagnostics_path', 'claude-mirror/diagnostics'), '/');
        $helpPrefix = '/' . trim((string) config('claude-mirror.routes.help_prefix', 'claude-mirror/help'), '/');

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Laravel Claude Mirror API',
                'version' => '2.0.0',
                'description' => "Claude.ai Web Mirror & Dual API Gateway in Laravel (powered exclusively by your connected Claude.ai accounts & Claude models): native Anthropic Messages API ({$openaiPrefix}/messages) plus an OpenAI-compatible JSON adapter ({$openaiPrefix}/chat/completions, {$openaiPrefix}/models) included as a universal protocol bridge for OpenAI-only IDEs, apps, and SDKs alongside full web reverse proxy & Artifacts isolation.",
            ],
            'externalDocs' => [
                'description' => 'Help, Architecture & Operations Guide',
                'url' => rtrim($serverUrl, '/') . $helpPrefix,
            ],
            'servers' => [['url' => $serverUrl, 'description' => 'Active Laravel Claude Mirror instance']],
            'tags' => [
                ['name' => 'Anthropic & OpenAI Gateway', 'description' => "Native Anthropic ({$openaiPrefix}/messages) & universal OpenAI-format JSON adapter ({$openaiPrefix}/chat/completions) powered strictly by Claude.ai accounts ({$openaiPrefix}/*)"],
                ['name' => 'Conversations & Attachments', 'description' => "Tracked conversation history, search, Markdown/JSON export & uploads ({$mirrorApiPrefix}/*)"],
                ['name' => 'Health, Runtime & Sessions', 'description' => 'Diagnostics, pool stats, dynamic Redis/server settings & session CRUD'],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => ['type' => 'http', 'scheme' => 'bearer'],
                    'AnthropicApiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'x-api-key'],
                ],
                'schemas' => [
                    'AnthropicMessagesRequest' => [
                        'type' => 'object',
                        'required' => ['model', 'messages'],
                        'properties' => [
                            'model' => ['type' => 'string', 'default' => 'claude-sonnet-5-5'],
                            'max_tokens' => ['type' => 'integer', 'default' => 4096],
                            'system' => ['type' => ['string', 'array']],
                            'messages' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'stream' => ['type' => 'boolean', 'default' => false],
                            'conversation_id' => ['type' => 'string'],
                            'one_shot' => ['type' => 'boolean', 'default' => false],
                        ],
                    ],
                    'OpenAiChatRequest' => [
                        'type' => 'object',
                        'required' => ['model', 'messages'],
                        'properties' => [
                            'model' => ['type' => 'string', 'default' => 'claude-sonnet-5-5'],
                            'messages' => ['type' => 'array', 'items' => ['type' => 'object']],
                            'stream' => ['type' => 'boolean', 'default' => false],
                            'conversation_id' => ['type' => 'string'],
                            'one_shot' => ['type' => 'boolean', 'default' => false],
                        ],
                    ],
                ],
            ],
            'paths' => [
                "{$openaiPrefix}/models" => [
                    'get' => ['tags' => ['Anthropic & OpenAI Gateway'], 'summary' => 'List live Claude models (Anthropic + OpenAI compatible)', 'security' => [['BearerAuth' => []], ['AnthropicApiKey' => []]], 'responses' => ['200' => ['description' => 'Model list']]],
                ],
                "{$openaiPrefix}/messages" => [
                    'post' => [
                        'tags' => ['Anthropic & OpenAI Gateway'],
                        'summary' => 'Anthropic Messages API (JSON & native SSE)',
                        'security' => [['AnthropicApiKey' => []], ['BearerAuth' => []]],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/AnthropicMessagesRequest']]]],
                        'responses' => ['200' => ['description' => 'Message JSON or SSE event stream']],
                    ],
                ],
                "{$openaiPrefix}/chat/completions" => [
                    'post' => [
                        'tags' => ['Anthropic & OpenAI Gateway'],
                        'summary' => 'OpenAI Chat Completions API (JSON & SSE [DONE])',
                        'security' => [['BearerAuth' => []], ['AnthropicApiKey' => []]],
                        'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/OpenAiChatRequest']]]],
                        'responses' => ['200' => ['description' => 'Completion JSON or SSE stream']],
                    ],
                ],
                "{$openaiPrefix}/capabilities" => [
                    'get' => ['tags' => ['Anthropic & OpenAI Gateway'], 'summary' => 'Inspect active gateway features and transport mode', 'responses' => ['200' => ['description' => 'Capabilities JSON']]],
                ],
                "{$mirrorApiPrefix}/conversations" => [
                    'get' => ['tags' => ['Conversations & Attachments'], 'summary' => 'List tracked conversations', 'responses' => ['200' => ['description' => 'Conversations list']]],
                ],
                "{$mirrorApiPrefix}/conversations/search" => [
                    'get' => ['tags' => ['Conversations & Attachments'], 'summary' => 'Search tracked conversations', 'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'Matching conversations']]],
                ],
                "{$mirrorApiPrefix}/conversations/{id}" => [
                    'get' => ['tags' => ['Conversations & Attachments'], 'summary' => 'Get conversation history', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'Conversation details']]],
                    'delete' => ['tags' => ['Conversations & Attachments'], 'summary' => 'Delete conversation', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]], 'responses' => ['200' => ['description' => 'Deleted']]],
                ],
                "{$mirrorApiPrefix}/conversations/{id}/export" => [
                    'get' => ['tags' => ['Conversations & Attachments'], 'summary' => 'Export conversation as JSON or Markdown', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']], ['name' => 'format', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['json', 'markdown']]]], 'responses' => ['200' => ['description' => 'Exported conversation']]],
                ],
                "{$mirrorApiPrefix}/files" => [
                    'post' => ['tags' => ['Conversations & Attachments'], 'summary' => 'Upload attachment or binary image/file for Playground/API', 'responses' => ['200' => ['description' => 'Prepared attachment or upstream file_uuid']]],
                ],
                $healthPath => [
                    'get' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Pool, transport, artifacts & Redis readiness health JSON', 'responses' => ['200' => ['description' => 'Health status']]],
                ],
                $diagPath => [
                    'get' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Detailed sanitized runtime & cache diagnostics', 'responses' => ['200' => ['description' => 'Diagnostics JSON']]],
                ],
                "{$mirrorApiPrefix}/session" => [
                    'get' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Inspect active session pool metadata (sanitized)', 'responses' => ['200' => ['description' => 'Pool snapshot']]],
                    'post' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Import sessionKey / Cookie / calude.txt programmatically', 'responses' => ['200' => ['description' => 'Saved token summary']]],
                    'delete' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Delete stored token by id', 'responses' => ['200' => ['description' => 'Deleted']]],
                ],
                "{$mirrorApiPrefix}/settings/runtime" => [
                    'get' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Read sanitized runtime overrides & Redis state', 'responses' => ['200' => ['description' => 'Runtime settings']]],
                    'put' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Save & apply live DB overrides', 'responses' => ['200' => ['description' => 'Updated overrides']]],
                    'delete' => ['tags' => ['Health, Runtime & Sessions'], 'summary' => 'Reset DB overrides back to .env defaults', 'responses' => ['200' => ['description' => 'Overrides cleared']]],
                ],
            ],
        ];
    }
}
