<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Super admin ou sous-admin. */
class EnsurePlatformUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->user()?->role, ['super_admin', 'sous_admin'], true) || Impersonate::restaurantId($request)) {
            return response()->json(['message' => 'Accès réservé à l\'administration de la plateforme.'], 403);
        }

        return $next($request);
    }
}
