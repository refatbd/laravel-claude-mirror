<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Refatbd\LaravelClaudeMirror\Services\DynamicConfigService;
use Symfony\Component\HttpFoundation\Response;

class PrepareClaudeMirrorRuntime
{
    public function __construct(
        protected DynamicConfigService $dynamicConfig
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->dynamicConfig->ensureApplied();
        return $next($request);
    }
}
