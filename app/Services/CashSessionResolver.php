<?php

namespace App\Services;

use App\Models\CashSession;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;

class CashSessionResolver
{
    /**
     * Session de caisse à laquelle rattacher un paiement en espèces.
     * 1) celle ouverte par la personne qui encaisse ; 2) sinon l'unique session ouverte ;
     * 3) plusieurs sessions sans qu'aucune soit la sienne : refus 422.
     * Aucune session : refus 422 seulement si cash.require_open_session est actif.
     */
    public static function forCash(User $user, string $restaurantId): ?CashSession
    {
        $open = CashSession::whereHas('cashRegister', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->where('status', 'open')
            ->get();

        if ($open->isEmpty()) {
            if (config('cash.require_open_session')) {
                self::refuse("Aucune session de caisse ouverte. Ouvrez la caisse avant d'encaisser en espèces.");
            }

            return null;
        }

        $mine = $open->where('opened_by', $user->id);
        if ($mine->count() === 1) {
            return $mine->first();
        }

        if ($open->count() === 1) {
            return $open->first();
        }

        self::refuse('Plusieurs sessions de caisse sont ouvertes : ouvrez une session à votre nom pour encaisser en espèces.');
    }
    /**
     * Une caissière encaisse seulement avec sa propre session ouverte, quel que soit le moyen de paiement.
     * Gérant et administrateur gardent la règle habituelle. Actif avec cash.require_open_session.
     */
    public static function ensureCanCollect(User $user, string $restaurantId): void
    {
        if (! config('cash.require_open_session') || $user->role !== 'cashier') {
            return;
        }

        $hasOwn = CashSession::whereHas('cashRegister', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->where('status', 'open')
            ->where('opened_by', $user->id)
            ->exists();

        if (! $hasOwn) {
            self::refuse("Vous n'avez pas de session de caisse ouverte à votre nom : ouvrez votre session pour encaisser.");
        }
    }
    private static function refuse(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 422));
    }
}
