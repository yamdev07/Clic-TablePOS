<?php

namespace App\Http\Middleware;

use App\Models\PlatformLog;
use App\Models\Restaurant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jeton « impersonate:{restaurant} » : le compte plateforme agit comme administrateur
 * de ce restaurant, en mémoire seulement, le temps de la requête.
 */
class Impersonate
{
    public static function restaurantId(Request $request): ?string
    {
        foreach ((array) ($request->user()?->currentAccessToken()?->abilities ?? []) as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'impersonate:')) {
                return substr($ability, strlen('impersonate:'));
            }
        }

        return null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $restaurantId = self::restaurantId($request);
        if (! $restaurantId) {
            return $next($request);
        }

        $user = $request->user();
        $restaurant = Restaurant::whereNull('deleted_at')->find($restaurantId);
        if (! in_array($user->role, ['super_admin', 'sous_admin'], true) || ! $restaurant) {
            return response()->json(['message' => 'Accès au restaurant terminé.'], 403);
        }
        if (! $request->isMethodSafe() && $request->is('api/users', 'api/users/*')) {
            return response()->json(['message' => 'La gestion des comptes se fait depuis l\'espace plateforme.'], 403);
        }

        $request->attributes->set('platform_actor', ['name' => $user->name, 'role' => $user->role]);
        $user->forceFill(['restaurant_id' => $restaurant->id, 'role' => 'admin', 'name' => $user->name.' (Plateforme)']);
        $user->setRelation('restaurant', $restaurant);
        $user->setAttribute('impersonating', true);

        $response = $next($request);

        if (! $request->isMethodSafe() && $response->isSuccessful()) {
            $ended = $request->is('api/logout');
            PlatformLog::record($request, $ended ? 'impersonation.ended' : 'impersonation.action', 'restaurant',
                $restaurant->id, $restaurant->name, $ended ? 'Sortie du restaurant' : $request->method().' '.$request->path());
        }

        return $response;
    }
}
