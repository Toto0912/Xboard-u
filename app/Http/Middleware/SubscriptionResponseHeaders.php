<?php

namespace App\Http\Middleware;

use Closure;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionResponseHeaders
{
    private const CONFLICTING_CACHE_DIRECTIVES = [
        'public',
        's-maxage',
        'max-age',
        'immutable',
        'stale-while-revalidate',
        'stale-if-error',
    ];

    public function handle($request, Closure $next)
    {
        $response = $next($request);
        if (!$response instanceof Response) {
            return $response;
        }

        foreach (self::CONFLICTING_CACHE_DIRECTIVES as $directive) {
            $response->headers->removeCacheControlDirective($directive);
        }
        $response->headers->addCacheControlDirective('private');
        $response->headers->addCacheControlDirective('no-store');

        $vary = [];
        $seen = [];
        $hasWildcard = false;
        foreach ($response->getVary() as $header) {
            $header = trim($header);
            if ($header === '') {
                continue;
            }
            if ($header === '*') {
                $hasWildcard = true;
                break;
            }
            $lower = strtolower($header);
            if (!isset($seen[$lower])) {
                $seen[$lower] = true;
                $vary[] = $header;
            }
        }

        if ($hasWildcard) {
            $response->setVary('*', true);
        } else {
            if (!isset($seen['user-agent'])) {
                $vary[] = 'User-Agent';
            }
            $response->setVary($vary, true);
        }

        return $response;
    }
}
