<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PlatformSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        // Labs are vulnerable on purpose and set their own headers, see LabSecurityHeaders.
        if ($request->is('lab/*')) {
            return $response;
        }

        // The mystery lab form redirects to the lab's own subdomain when that mode is on.
        $labHosts = ($domain = config('lab.wildcard_domain')) ? " https://*.{$domain}" : '';

        $response->headers->add([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'self'; script-src 'none'; object-src 'none'; base-uri 'self'; "
                ."form-action 'self'{$labHosts}; frame-ancestors 'none'; frame-src https://www.youtube.com; "
                ."style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'",
        ]);

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
