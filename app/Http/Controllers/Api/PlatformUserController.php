<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformLog;
use App\Models\User;
use Illuminate\Http\Request;

/** Comptes de toute la plateforme (super_admin uniquement). */
class PlatformUserController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'status' => 'nullable|in:active,blocked,platform',
            'search' => 'nullable|string|max:100',
        ]);

        $suspended = fn ($q) => $q->where('status', 'suspended');
        $blocked = fn ($q) => $q->where(fn ($q) => $q->where('is_active', false)
            ->orWhereNotNull('blocked_at')
            ->orWhereHas('restaurant', $suspended));
        $active = fn ($q) => $q->where('is_active', true)->whereNull('blocked_at')->whereDoesntHave('restaurant', $suspended);
        $platform = fn ($q) => $q->where('role', 'super_admin');
        $filters = ['active' => $active, 'blocked' => $blocked, 'platform' => $platform];

        $users = User::query()
            ->select('id', 'restaurant_id', 'name', 'email', 'role', 'is_active', 'last_login_at', 'blocked_at', 'blocked_reason')
            ->with('restaurant:id,name,status')
            ->when($request->status, fn ($q, $status) => $filters[$status]($q))
            ->when($request->search, function ($q, $search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like])
                    ->orWhereHas('restaurant', fn ($r) => $r->whereRaw('lower(name) like ?', [$like])));
            })
            ->orderByRaw("case when role = 'super_admin' then 0 else 1 end")
            ->orderBy('name')
            ->paginate(25);

        return response()->json([
            'users' => $users,
            'counts' => [
                'total' => User::count(),
                'active' => $active(User::query())->count(),
                'blocked' => $blocked(User::query())->count(),
                'platform' => $platform(User::query())->count(),
            ],
        ]);
    }

    // Pas de route model binding : il ne chercherait que dans le restaurant du compte connecté.
    public function block(Request $request, string $id)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $user = User::findOrFail($id);
        abort_if($user->isSuperAdmin(), 422, 'Le Super Administrateur ne peut pas être bloqué.');

        if (! $user->blocked_at) {
            $reason = ($data['reason'] ?? null) ?: 'Suspension administrative par la plateforme.';
            $user->forceFill(['blocked_at' => now(), 'blocked_reason' => $reason, 'blocked_by' => $request->user()->id])->save();
            $user->tokens()->delete();
            PlatformLog::record($request, 'user.blocked', 'user', $user->id, $user->name, "Compte bloqué. Motif : {$reason}");
        }

        return response()->json(['message' => 'Compte bloqué']);
    }

    public function unblock(Request $request, string $id)
    {
        $user = User::findOrFail($id);

        if ($user->blocked_at) {
            $user->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_by' => null])->save();
            PlatformLog::record($request, 'user.unblocked', 'user', $user->id, $user->name, 'Compte réactivé');
        }

        return response()->json(['message' => 'Compte débloqué']);
    }
}
