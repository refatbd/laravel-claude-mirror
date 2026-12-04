<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Services\SecurityService;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeAdmin
{
    public function __construct(
        protected SecurityService $security
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->security->authorizeAdmin($request)) {
            if ($this->security->hasAdminKeyConfigured() && !$request->expectsJson() && $request->isMethod('get')) {
                $prefix = '/' . trim((string) config('claude-mirror.routes.admin_prefix', 'claude-mirror/admin'), '/');
                return redirect()->to($prefix . '/login');
            }

            if ($request->expectsJson()) {
                return response()->json(['error' => 'Forbidden: Claude Mirror admin authorization denied.'], 403);
            }

            return response('Forbidden: Claude Mirror admin authorization denied.', 403);
        }

        return $next($request);
    }
}
