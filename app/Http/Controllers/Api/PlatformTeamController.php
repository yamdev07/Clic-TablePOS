<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Équipe des sous-admins (super_admin uniquement). */
class PlatformTeamController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
        ]);

        $user = new User;
        $user->forceFill([
            ...$data,
            'id' => (string) Str::uuid(),
            'password' => Hash::make($data['password']),
            'role' => 'sous_admin',
            'is_active' => true,
            'promoted_by' => $request->user()->id,
            'promoted_at' => now(),
        ])->save();
        PlatformLog::record($request, 'team.appointed', 'user', $user->id, $user->name, 'Compte Sous-Admin créé');

        return response()->json(['id' => $user->id], 201);
    }

    public function appoint(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        abort_if(in_array($user->role, ['super_admin', 'sous_admin'], true), 422, 'Ce compte fait déjà partie de la plateforme.');
        abort_if($user->blocked_at || ! $user->is_active, 422, 'Ce compte est bloqué ou désactivé.');
        abort_if($user->role === 'admin' && ! User::where('restaurant_id', $user->restaurant_id)->where('role', 'admin')
            ->where('is_active', true)->whereNull('blocked_at')->whereKeyNot($user->id)->exists(),
            422, 'Ce compte est le seul administrateur de son restaurant.');

        $user->forceFill([
            'previous_role' => $user->role,
            'previous_restaurant_id' => $user->restaurant_id,
            'role' => 'sous_admin',
            'restaurant_id' => null,
            'promoted_by' => $request->user()->id,
            'promoted_at' => now(),
        ])->save();
        $user->tokens()->delete();
        PlatformLog::record($request, 'team.appointed', 'user', $user->id, $user->name, 'Compte nommé Sous-Admin');

        return response()->json(['message' => 'Sous-Admin nommé']);
    }

    public function revoke(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        abort_unless($user->role === 'sous_admin', 422, 'Ce compte n\'est pas Sous-Admin.');

        // Sans ancien rôle (compte créé directement), le compte est désactivé.
        $restore = $user->previous_role && $user->previous_restaurant_id;
        $user->forceFill([
            'role' => $restore ? $user->previous_role : 'waiter',
            'restaurant_id' => $restore ? $user->previous_restaurant_id : null,
            'is_active' => (bool) $restore,
            'previous_role' => null,
            'previous_restaurant_id' => null,
            'promoted_by' => null,
            'promoted_at' => null,
        ])->save();
        $user->tokens()->delete();
        PlatformLog::record($request, 'team.revoked', 'user', $user->id, $user->name,
            $restore ? 'Rôle Sous-Admin retiré, ancien rôle rétabli' : 'Rôle Sous-Admin retiré, compte désactivé');

        return response()->json(['message' => 'Sous-Admin révoqué']);
    }
}
