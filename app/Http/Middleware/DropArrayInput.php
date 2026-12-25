<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** No platform form sends arrays, and "?search[]=x" would crash the controllers that expect text. */
class DropArrayInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->query->replace(array_filter($request->query->all(), is_scalar(...)));
        if (! $request->isJson()) {
            $request->request->replace(array_filter($request->request->all(), is_scalar(...)));
        }

        return $next($request);
    }
}
