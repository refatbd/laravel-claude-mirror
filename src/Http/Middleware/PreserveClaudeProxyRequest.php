<?php

declare(strict_types=1);

namespace Refatbd\LaravelClaudeMirror\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PreserveClaudeProxyRequest
{
    public const RELEASE_SLOT = 'claude_mirror.release_proxy_slot';

    public function handle(Request $request, Closure $next): Response
    {
        $ignoreUserAbort = ignore_user_abort(true);
        $response = null;

        try {
            return $response = $next($request);
        } finally {
            try {
                $release = $request->attributes->get(self::RELEASE_SLOT);
                if (!$response instanceof StreamedResponse && $release instanceof Closure) {
                    $release(false, 502, 'Claude proxy ended before releasing the request slot.');
                }
            } finally {
                ignore_user_abort((bool) $ignoreUserAbort);
            }
        }
    }
}
