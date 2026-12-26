<?php

namespace App\Http\Middleware;

class SecureTransport
{
    public function handle($request, $next)
    {
        if (app()->isProduction()) {
            abort_unless($request->isSecure() && $request->getHost() === parse_url(config('app.url'), PHP_URL_HOST), 403);
        }
        $response = $next($request);
        if ($request->user() && ! $request->is('hooks/*')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
