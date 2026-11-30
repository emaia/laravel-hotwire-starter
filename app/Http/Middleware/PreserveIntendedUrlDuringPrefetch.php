<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PreserveIntendedUrlDuringPrefetch
{
    /**
     * Keep speculative requests from choosing where the next sign-in or confirmation lands.
     *
     * Turbo prefetches links on hover, so a guest redirect from `auth`, `verified` or
     * `password.confirm` would otherwise replace the page the visitor opened with the hovered link.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! self::isPrefetch($request)) {
            return $next($request);
        }

        $session = $request->session();
        $intended = $session->get('url.intended');
        $response = $next($request);
        $intended === null ? $session->forget('url.intended') : $session->put('url.intended', $intended);

        return $response;
    }

    private static function isPrefetch(Request $request): bool
    {
        if ($request->prefetch()) {
            return true;
        }

        foreach (['X-Sec-Purpose', 'Sec-Purpose'] as $header) {
            if (str_contains(strtolower((string) $request->header($header)), 'prefetch')) {
                return true;
            }
        }

        return false;
    }
}
