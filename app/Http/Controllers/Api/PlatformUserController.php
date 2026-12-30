<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PlatformLog;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Comptes de toute la plateforme (super_admin uniquement). */
class PlatformUserController extends Controller
{
    public function index(Request $request)
    {
        $request->validate([
            'status' => 'nullable|in:active,blocked,platform',
            'search' => 'nullable|string|max:100',
        ]);

               // Un Sous-Admin ne voit pas les autres sous-admins (mais voit son propre compte)
        $base = fn () => User::query()->whereNull('archived_at')
            ->whereDoesntHave('restaurant', fn ($q) => $q->whereNotNull('deleted_at'))
            ->when(! $request->user()->isSuperAdmin(), fn ($q) => $q->where(
                fn ($q) => $q->where('role', '!=', 'sous_admin')->orWhere('id', $request->user()->id)
            ));
        $suspended = fn ($q) => $q->where('status', 'suspended');
        $blocked = fn ($q) => $q->where(fn ($q) => $q->where('is_active', false)
            ->orWhereNotNull('blocked_at')
            ->orWhereHas('restaurant', $suspended));
        $active = fn ($q) => $q->where('is_active', true)->whereNull('blocked_at')->whereDoesntHave('restaurant', $suspended);
        $platform = fn ($q) => $q->whereIn('role', ['super_admin', 'sous_admin']);
        $filters = ['active' => $active, 'blocked' => $blocked, 'platform' => $platform];

        $users = $base()
            ->select('id', 'restaurant_id', 'name', 'email', 'role', 'is_active', 'last_login_at', 'blocked_at', 'blocked_reason', 'platform_note', 'previous_role', 'promoted_at')
            ->with('restaurant:id,name,status')
            ->when($request->status, fn ($q, $status) => $filters[$status]($q))
            ->when($request->search, function ($q, $search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like])
                    ->orWhereHas('restaurant', fn ($r) => $r->whereRaw('lower(name) like ?', [$like])));
            })
            ->orderByRaw("case role when 'super_admin' then 0 when 'sous_admin' then 1 else 2 end")
            ->orderBy('name')
            ->paginate(25);
        $users->getCollection()->each->makeVisible('platform_note');

        return response()->json([
            'users' => $users,
            'restaurants' => Restaurant::whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
            'counts' => [
                'total' => $base()->count(),
                'active' => $active($base())->count(),
                'blocked' => $blocked($base())->count(),
                'platform' => $platform($base())->count(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:6',
            'role' => 'required|in:admin,manager,waiter,kitchen,cashier',
            'restaurant_id' => 'required|exists:restaurants,id',
        ]);

        $user = User::create([...$data, 'id' => (string) Str::uuid(), 'password' => Hash::make($data['password']), 'is_active' => true]);
        PlatformLog::record($request, 'user.created', 'user', $user->id, $user->name, "Compte créé ({$user->email})");

        return response()->json(['id' => $user->id], 201);
    }

    public function update(Request $request, string $id)
    {
        $user = User::findOrFail($id);
        abort_if($user->isSuperAdmin(), 422, 'Le compte Super Administrateur est protégé.');
        $this->guardTarget($request, $user);
        abort_if($request->filled('password') && ! $request->user()->isSuperAdmin(), 403, 'Seul le Super Administrateur réinitialise un mot de passe.');

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => 'nullable|string|min:6',
            'platform_note' => 'nullable|string|max:1000',
        ]);

        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
            'platform_note' => $data['platform_note'] ?? null,
        ]);

        $newPassword = ! empty($data['password']);
        if ($newPassword) {
            $user->password = Hash::make($data['password']);
        }

        if ($user->isDirty()) {
            $user->save();
            if ($newPassword) {
                $user->tokens()->delete();
            }
            PlatformLog::record($request, $newPassword ? 'user.password_reset' : 'user.updated', 'user', $user->id, $user->name,
                $newPassword ? 'Mot de passe réinitialisé' : 'Informations ou note mises à jour');
        }

        return response()->json(['message' => 'Compte mis à jour']);
    }

    public function destroy(Request $request, string $id)
    {
        $user = User::whereNull('archived_at')->findOrFail($id);
        abort_if($user->isSuperAdmin(), 422, 'Le Super Administrateur ne peut pas être supprimé.');
        abort_if($user->role === 'admin' && ! User::where('restaurant_id', $user->restaurant_id)->where('role', 'admin')
            ->whereNull('archived_at')->whereKeyNot($user->id)->exists(),
            422, 'Seul administrateur de son restaurant : supprimez plutôt le restaurant.');

        $user->forceFill(['archived_at' => now(), 'is_active' => false])->save();
        $user->tokens()->delete();
        PlatformLog::record($request, 'user.deleted', 'user', $user->id, $user->name, "Compte supprimé ({$user->email})");

        return response()->json(['message' => 'Compte supprimé']);
    }

    private function guardTarget(Request $request, User $user): void
    {
        abort_if(in_array($user->role, ['super_admin', 'sous_admin'], true) && ! $request->user()->isSuperAdmin(),
            403, 'Réservé au Super Administrateur.');
    }

    // Pas de route model binding : il ne chercherait que dans le restaurant du compte connecté.
    public function block(Request $request, string $id)
    {
        $data = $request->validate(['reason' => 'nullable|string|max:255']);
        $user = User::findOrFail($id);
        abort_if($user->isSuperAdmin(), 422, 'Le Super Administrateur ne peut pas être bloqué.');
        $this->guardTarget($request, $user);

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
        $this->guardTarget($request, $user);

        if ($user->blocked_at) {
            $user->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_by' => null])->save();
            PlatformLog::record($request, 'user.unblocked', 'user', $user->id, $user->name, 'Compte réactivé');
        }

        return response()->json(['message' => 'Compte débloqué']);
    }
}
