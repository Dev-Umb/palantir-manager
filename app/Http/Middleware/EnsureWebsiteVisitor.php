<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureWebsiteVisitor
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->getHost() === 'en.xygmb.com', 404);

        if ($request->headers->has('Origin') || ! $request->isMethod('GET')) {
            abort_unless($request->header('Origin') === 'https://en.xygmb.com', 403);
        }

        if (! $request->isMethod('GET')) {
            abort_unless($request->isJson(), 415);
        }

        abort_if(strlen($request->getContent()) > 32768, 413);
        if (! $request->routeIs('website.visitor.status')) {
            $token = $request->bearerToken();
            abort_unless(is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token), 401);
            $request->attributes->set('visitor_hash', hash('sha256', $token));
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
