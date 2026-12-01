<?php

namespace App\Http\Controllers\Api;
use App\Events\CashUpdated;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Services\LogService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CashRegisterController extends Controller
{
    private const READ_ROLES = ['admin', 'manager', 'cashier'];

    private const WRITE_ROLES = ['admin', 'manager'];

    private function ensureBelongsToRestaurant(Request $request, CashRegister $register): void
    {
        abort_unless(
            (string) $register->restaurant_id === (string) $request->user()->restaurant_id,
            404
        );
    }

    private function serialize(CashRegister $register): array
    {
        $session = $register->openSession;

        return array_merge($register->withoutRelations()->toArray(), [
            'open_session' => $session ? [
                'id' => $session->id,
                'code' => $session->code,
                'opening_balance' => (int) $session->opening_balance,
                'opened_at' => $session->opened_at?->toIso8601String(),
                'opened_by' => $session->opener
                    ? ['id' => $session->opener->id, 'name' => $session->opener->name]
                    : null,
            ] + $session->totals() : null,
        ]);
    }

    public function index(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, self::READ_ROLES, true),
            403,
            "Vous n'êtes pas autorisé à consulter les caisses."
        );

        $registers = CashRegister::where('restaurant_id', $request->user()->restaurant_id)
             ->with('openSession.opener:id,name')
            ->withCount(['sessions as closed_sessions_count' => fn ($q) => $q->where('status', 'closed')])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $registers->map(fn (CashRegister $r) => $this->serialize($r))->values()]);
    }

    public function sessions(Request $request, CashRegister $register)
    {
        $this->ensureBelongsToRestaurant($request, $register);

        abort_unless(
            in_array($request->user()->role, self::READ_ROLES, true),
            403,
            "Vous n'êtes pas autorisé à consulter les sessions de caisse."
        );

        $sessions = $register->sessions()
            ->with(['opener:id,name', 'closer:id,name'])
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['data' => $sessions->map(fn (CashSession $s) => [
            'id' => $s->id,
            'code' => $s->code,
            'status' => $s->status,
            'opened_at' => $s->opened_at?->toIso8601String(),
            'closed_at' => $s->closed_at?->toIso8601String(),
            'opening_balance' => (int) $s->opening_balance,
            // Session ouverte : solde théorique calculé en direct
            'expected_balance' => $s->status === 'open' ? $s->expectedBalance() : $s->expected_balance,
            'closing_balance' => $s->closing_balance,
            'difference' => $s->difference,
            'opened_by' => $s->opener ? ['id' => $s->opener->id, 'name' => $s->opener->name] : null,
            'closed_by' => $s->closer ? ['id' => $s->closer->id, 'name' => $s->closer->name] : null,
        ])->values()]);
    }

    public function store(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, self::WRITE_ROLES, true),
            403,
            "Vous n'êtes pas autorisé à créer une caisse."
        );

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'location' => 'nullable|string|max:150',
        ]);

        $register = CashRegister::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $request->user()->restaurant_id,
            'name' => $validated['name'],
            'location' => $validated['location'] ?? null,
            'is_active' => true,
        ]);

        LogService::log($request, 'cash_register.created',
            "Caisse \"{$register->name}\" créée",
            'cash_register', $register->id);

                CashUpdated::notify($request->user()->restaurant_id, 'cash_register.changed');

        return response()->json($register->fresh(), 201);
    }

    public function update(Request $request, CashRegister $register)
    {
        $this->ensureBelongsToRestaurant($request, $register);

        abort_unless(
            in_array($request->user()->role, self::WRITE_ROLES, true),
            403
        );

        $validated = $request->validate([
            'name' => 'sometimes|string|max:100',
            'location' => 'sometimes|nullable|string|max:150',
            'is_active' => 'sometimes|boolean',
        ]);

        $register->update($validated);

        LogService::log($request, 'cash_register.updated',
            "Caisse \"{$register->name}\" modifiée",
            'cash_register', $register->id);

               CashUpdated::notify($request->user()->restaurant_id, 'cash_register.changed');

        return response()->json($register->fresh());
    }

    public function destroy(Request $request, CashRegister $register)
    {
        $this->ensureBelongsToRestaurant($request, $register);

        abort_unless(
            in_array($request->user()->role, self::WRITE_ROLES, true),
            403
        );

        if ($register->sessions()->exists()) {
            return response()->json([
                'message' => 'Impossible de supprimer une caisse ayant des sessions. Désactivez-la plutôt.',
            ], 422);
        }

        $name = $register->name;
        $register->delete();

        LogService::log($request, 'cash_register.deleted',
            "Caisse \"{$name}\" supprimée",
            'cash_register', null);

               CashUpdated::notify($request->user()->restaurant_id, 'cash_register.changed');

        return response()->json(null, 204);
    }
}
