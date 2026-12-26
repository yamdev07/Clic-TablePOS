<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\PlatformLog;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Administration de la plateforme SaaS (super_admin uniquement).
 * L'activation des abonnements est manuelle : le super admin passe
 * le restaurant en « active » après réception du paiement.
 */
class PlatformController extends Controller
{
    public function stats()
    {
        $byStatus = Restaurant::whereNull('deleted_at')->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'restaurants' => $byStatus->sum(),
            'active' => (int) ($byStatus['active'] ?? 0),
            'trial' => (int) ($byStatus['trial'] ?? 0),
            'suspended' => (int) ($byStatus['suspended'] ?? 0),
            'trials_expired' => Restaurant::whereNull('deleted_at')->where('status', 'trial')->where('trial_ends_at', '<', now())->count(),
            'orders_last_30d' => Order::where('created_at', '>=', now()->subDays(30))->count(),
        ]);
    }

    public function index(Request $request)
    {
        $request->validate([
            'status' => 'nullable|in:active,trial,suspended',
            'search' => 'nullable|string|max:100',
        ]);

        $restaurants = Restaurant::query()
            ->whereNull('deleted_at')
            ->select('id', 'name', 'slug', 'email', 'phone', 'status', 'trial_ends_at', 'created_at', 'address', 'suspended_reason', 'platform_note')
            ->with(['users' => fn ($q) => $q->where('role', 'admin')->orderBy('created_at')->select('id', 'restaurant_id', 'name')])
            ->withCount(['users', 'tables', 'orders'])
            ->when($request->status, fn ($q, $status) => $q->where('status', $status))
            ->when($request->search, function ($q, $search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($q) => $q->whereRaw('lower(name) like ?', [$like])
                    ->orWhereRaw('lower(email) like ?', [$like]));
            })
            ->orderByDesc('created_at')
            ->paginate(25);
        $restaurants->getCollection()->each->makeVisible(['suspended_reason', 'platform_note']);

        return response()->json($restaurants);
    }

    public function show(Restaurant $restaurant)
    {
        $restaurant->loadCount(['users', 'tables', 'orders', 'menuItems']);
        $restaurant->load(['users' => fn ($q) => $q->select('id', 'restaurant_id', 'name', 'email', 'role', 'is_active', 'last_login_at')]);
        $restaurant->setAttribute(
            'last_order_at',
            $restaurant->orders()->latest()->value('created_at')
        );

        return response()->json($restaurant);
    }

    public function update(Request $request, Restaurant $restaurant)
    {
        $data = $request->validate([
            'status' => 'sometimes|in:active,trial,suspended',
            'trial_ends_at' => 'sometimes|nullable|date',
            'reason' => 'nullable|string|max:255',
            'platform_note' => 'sometimes|nullable|string|max:1000',
        ]);

        $oldStatus = $restaurant->status;
        $restaurant->fill(Arr::only($data, ['status', 'trial_ends_at']));
        if (array_key_exists('platform_note', $data)) {
            $restaurant->platform_note = $data['platform_note'];
        }
        if ($restaurant->status !== 'suspended') {
            $restaurant->suspended_reason = null;
        } elseif ($oldStatus !== 'suspended') {
            $restaurant->suspended_reason = ($data['reason'] ?? null) ?: 'Suspension administrative par la plateforme.';
        }
        $noteChanged = $restaurant->isDirty('platform_note');
        $restaurant->save();

        if ($noteChanged) {
            PlatformLog::record($request, 'restaurant.note_updated', 'restaurant', $restaurant->id, $restaurant->name, 'Note interne mise à jour');
        }

        if ($restaurant->status !== $oldStatus) {
            [$action, $label] = match ($restaurant->status) {
                'suspended' => ['restaurant.suspended', 'Restaurant suspendu. Motif : '.$restaurant->suspended_reason],
                'active' => ['restaurant.activated', 'Restaurant activé'],
                default => ['restaurant.trial', 'Restaurant remis en essai'],
            };
            PlatformLog::record($request, $action, 'restaurant', $restaurant->id, $restaurant->name, $label);
        }

        if (isset($data['trial_ends_at'])) {
            PlatformLog::record($request, 'restaurant.trial_extended', 'restaurant', $restaurant->id, $restaurant->name,
                "Essai prolongé jusqu'au ".$restaurant->trial_ends_at->format('d/m/Y'));
        }

        return response()->json($restaurant->only(['id', 'name', 'status', 'trial_ends_at']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'restaurant_name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email|unique:restaurants,email',
            'password' => ['required', Password::min(8)->mixedCase()->numbers()],
        ]);

        $restaurant = DB::transaction(function () use ($data) {
            $restaurant = Restaurant::create([
                'id' => (string) Str::uuid(),
                'name' => $data['restaurant_name'],
                'slug' => Restaurant::uniqueSlug($data['restaurant_name']),
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'status' => 'trial',
                'trial_ends_at' => now()->addDays(Restaurant::TRIAL_DAYS),
                'timezone' => 'Africa/Porto-Novo',
                'currency' => 'XOF',
            ]);
            User::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurant->id,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role' => 'admin',
                'is_active' => true,
            ]);

            return $restaurant;
        });

        PlatformLog::record($request, 'restaurant.created', 'restaurant', $restaurant->id, $restaurant->name, 'Restaurant créé avec son administrateur');

        return response()->json(['id' => $restaurant->id], 201);
    }

    public function destroy(Request $request, Restaurant $restaurant)
    {
        abort_if($restaurant->deleted_at, 404);

        $restaurant->forceFill(['deleted_at' => now()])->save();
        User::where('restaurant_id', $restaurant->id)->get()->each(fn (User $user) => $user->tokens()->delete());
        PlatformLog::record($request, 'restaurant.deleted', 'restaurant', $restaurant->id, $restaurant->name, 'Restaurant supprimé (archivé)');

        return response()->json(['message' => 'Restaurant supprimé']);
    }

    public function impersonate(Request $request, Restaurant $restaurant)
    {
        abort_if($restaurant->deleted_at, 404);

        $expires = now()->addHour();
        $token = $request->user()->createToken('impersonation', ["impersonate:{$restaurant->id}"], $expires);
        PlatformLog::record($request, 'impersonation.started', 'restaurant', $restaurant->id, $restaurant->name, 'Entrée dans le restaurant');

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $expires->toIso8601String(),
            'restaurant' => $restaurant->only(['id', 'name']),
        ]);
    }

    public function logs(Request $request)
    {
        $request->validate([
            'type' => 'nullable|in:user,restaurant,impersonation',
            'search' => 'nullable|string|max:100',
        ]);

        $logs = PlatformLog::query()
            ->when($request->type, fn ($q, $type) => $type === 'impersonation'
                ? $q->where('action', 'like', 'impersonation.%')
                : $q->where('target_type', $type))
            ->when($request->search, function ($q, $search) {
                $like = '%'.mb_strtolower($search).'%';
                $q->where(fn ($q) => $q->whereRaw('lower(target_name) like ?', [$like])
                    ->orWhereRaw('lower(actor_name) like ?', [$like])
                    ->orWhereRaw('lower(details) like ?', [$like]));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(25);

        return response()->json($logs);
    }
}
