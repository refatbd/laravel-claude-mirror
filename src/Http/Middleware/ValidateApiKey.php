<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates /v1 gateway endpoints (/v1/messages, /v1/chat/completions, /v1/models).
 * Accepts Bearer API key, Anthropic x-api-key header, ?api_key=, custom SaaS authenticator,
 * or HMAC-signed HttpOnly browser control cookie.
 */
class ValidateApiKey
{
    public function __construct(
        protected SecurityService $security
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->security->authorizePublicApi($request)) {
            $isAnthropic = str_ends_with('/' . ltrim($request->path(), '/'), '/messages')
                || $request->headers->has('anthropic-version')
                || $request->headers->has('x-api-key');

            $payload = $isAnthropic
                ? $this->security->anthropicErrorEnvelope(401, 'Invalid or missing API key.', 'authentication_error')
                : $this->security->apiErrorEnvelope(401, 'Invalid or missing API key in Authorization header.', null, 'invalid_api_key');

            return response()->json($payload, 401);
        }

        return $next($request);
    }
}
