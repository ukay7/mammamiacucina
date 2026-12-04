<?php

namespace App\Http\Middleware;

use App\Services\PasswordVault;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PasswordVaultHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(app()->isProduction() && ! $request->isSecure(), 403, 'Password Vault requires HTTPS.');
        abort_unless(app(PasswordVault::class)->available(), 503, 'Password Vault requires the PHP Sodium extension.');

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; object-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");

        return $response;
    }
}
