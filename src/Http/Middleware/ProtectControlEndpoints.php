<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects internal Claude Mirror JSON control, session, conversation, upload, and runtime endpoints.
 */
class ProtectControlEndpoints
{
    public function __construct(
        protected SecurityService $security
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->security->authorizeControlEndpoint($request)) {
            return response()->json([
                'error' => 'Unauthorized: provide a valid Bearer/x-api-key API key or load a Claude Mirror control page.',
            ], 401);
        }

        return $next($request);
    }
}
