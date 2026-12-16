<?php

namespace App\Http\Controllers\Api;

use App\Events\TableLayoutChanged;
use App\Events\TableStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\Table;
use App\Services\LogService;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TableController extends Controller
{
    private function ensureTableBelongsToRestaurant(
        Request $request,
        Table $table
    ): void {
        abort_unless(
            (string) $table->restaurant_id ===
            (string) $request->user()->restaurant_id,
            404
        );
    }
    private function ensureRole(Request $request, array $roles, string $message): void
    {
        abort_unless(in_array($request->user()->role, $roles, true), 403, $message);
    }
    /** Broadcast silencieux — ne casse pas la réponse si Reverb est absent. */
    private function tryBroadcast(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // Reverb indisponible — le polling frontend compensera
        }
    }

    public function index(Request $request)
    {
        return response()->json(
            Table::with(['currentOrder.items:id,order_id,item_name,quantity,kitchen_status,special_instructions,out_of_stock_at'])->where('restaurant_id', $request->user()->restaurant_id)
                ->orderBy('number')
                ->get()
        );
    }

    public function show(Request $request, Table $table)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);

        return response()->json($table->load(['currentOrder.items']));
    }

    public function store(Request $request)
    {           $this->ensureRole($request, ['admin', 'manager'], "Seuls l'administrateur et le gérant peuvent créer une table.");
             $request->validate([
                       'number' => [
                'required',
                'string',
                         Rule::unique('tables', 'number')->where(fn ($q) => $q
                    ->where('restaurant_id', $request->user()->restaurant_id)
                    ->where('space', $request->input('space') ?: 'Salle principale')
                    ->whereNull('deleted_at')),
            ],
            'space' => ['nullable', 'string', 'max:60'],
            'capacity' => 'integer|min:1|max:20',
            'x_position' => 'nullable|integer|min:0|max:2000',
            'y_position' => 'nullable|integer|min:0|max:2000',
        ]);

        $restaurantId = $request->user()->restaurant_id;
        $currentCount = Table::where('restaurant_id', $restaurantId)->count();

        if ($currentCount >= 50) {
            return response()->json([
                'message' => 'Limite atteinte : maximum 50 tables par restaurant.',
            ], 422);
        }

        $table = Table::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $request->user()->restaurant_id,
                      'number' => $request->number,
            'space' => $request->input('space') ?: 'Salle principale',
            'capacity' => $request->capacity ?? 4,
            'status' => 'free',
                        'x_position' => $request->integer('x_position'),
            'y_position' => $request->integer('y_position'),
            'qr_code' => 'https://clicettable.com/t/'.Str::random(8),
        ]);

        LogService::log($request, 'table.created',
            "Table {$table->number} créée (capacité : {$table->capacity})",
            'table', $table->id);

        return response()->json($table, 201);
    }
        public function createSpace(Request $request)
    {
        $this->ensureRole($request, ['admin', 'manager'], "Seuls l'administrateur et le gérant peuvent créer un espace.");

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'table_count' => ['required', 'integer', 'min:1', 'max:30'],
        ]);

        $restaurantId = $request->user()->restaurant_id;
        $name = $validated['name'];
        $count = $validated['table_count'];

        if (Table::where('restaurant_id', $restaurantId)->where('space', $name)->exists()) {
            return response()->json(['message' => 'Un espace porte déjà ce nom.'], 422);
        }

        if (Table::where('restaurant_id', $restaurantId)->count() + $count > 50) {
            return response()->json([
                'message' => 'Limite atteinte : maximum 50 tables par restaurant.',
            ], 422);
        }

               // Chaque espace numérote ses tables à partir de 1
        $lastNumber = 0;

        $tables = DB::transaction(function () use ($restaurantId, $name, $count, $lastNumber) {
            $created = [];
            for ($i = 0; $i < $count; $i++) {
                $created[] = Table::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_id' => $restaurantId,
                    'number' => (string) ($lastNumber + $i + 1),
                    'space' => $name,
                    'capacity' => 4,
                    'status' => 'free',
                    'x_position' => 40 + ($i % 6) * 145,
                    'y_position' => 40 + intdiv($i, 6) * 145,
                    'qr_code' => 'https://clicettable.com/t/'.Str::random(8),
                ]);
            }

            return $created;
        });

        LogService::log($request, 'space.created',
            "Espace {$name} créé ({$count} tables)",
            'table', null);

        return response()->json(['space' => $name, 'tables' => $tables], 201);
    }
        public function configureSpace(Request $request)
    {
        $this->ensureRole($request, ['admin', 'manager'], "Seuls l'administrateur et le gérant peuvent configurer les tables.");

        $validated = $request->validate([
            'space' => ['required', 'string', 'max:60'],
            'tables' => ['required', 'array', 'min:1', 'max:50'],
            'tables.*.capacity' => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        $restaurantId = $request->user()->restaurant_id;
        $space = $validated['space'];
        $capacities = array_map(fn ($t) => (int) $t['capacity'], array_values($validated['tables']));
        $target = count($capacities);

        $existing = Table::where('restaurant_id', $restaurantId)
            ->where('space', $space)
            ->get()
            ->sortBy(fn ($t) => (int) $t->number)
            ->values();

        if ($existing->isEmpty()) {
            return response()->json(['message' => 'Espace introuvable.'], 404);
        }

        $kept = $existing->take($target);
        $excess = $existing->slice($target);

        // Tout ou rien : une table à retirer qui n'est pas libre bloque toute la réduction
        foreach ($excess as $table) {
            if ($table->status !== 'free' || $table->current_order_id !== null || $table->orders()->whereNotIn('status', ['paid', 'cancelled'])->exists()) {
                return response()->json([
                    'message' => "Impossible de réduire l'espace : la table {$table->number} a une commande ou n'est pas libre.",
                ], 422);
            }
        }

        $total = Table::where('restaurant_id', $restaurantId)->count();
        $created = max(0, $target - $existing->count());
        if ($total - $excess->count() + $created > 50) {
            return response()->json([
                'message' => 'Limite atteinte : maximum 50 tables par restaurant.',
            ], 422);
        }

        DB::transaction(function () use ($restaurantId, $space, $capacities, $kept, $excess, $target) {
            foreach ($kept as $i => $table) {
                $table->update(['capacity' => $capacities[$i]]);
            }

            foreach ($excess as $table) {
                $table->delete();
            }

                    $lastNumber = Table::where('restaurant_id', $restaurantId)
                ->where('space', $space)
                ->pluck('number')
                ->filter(fn ($n) => ctype_digit((string) $n))
                ->map(fn ($n) => (int) $n)
                ->max() ?? 0;

            $taken = $kept->map(fn ($t) => [$t->x_position, $t->y_position])->all();

            for ($i = $kept->count(); $i < $target; $i++) {
                $n = 0;
                do {
                    $x = 40 + ($n % 6) * 145;
                    $y = 40 + intdiv($n, 6) * 145;
                    $n++;
                    $free = collect($taken)->every(fn ($p) => abs($p[0] - $x) >= 118 || abs($p[1] - $y) >= 118);
                } while (! $free);
                $taken[] = [$x, $y];

                Table::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_id' => $restaurantId,
                    'number' => (string) (++$lastNumber),
                    'space' => $space,
                    'capacity' => $capacities[$i],
                    'status' => 'free',
                    'x_position' => $x,
                    'y_position' => $y,
                    'qr_code' => 'https://clicettable.com/t/'.Str::random(8),
                ]);
            }
        });

        LogService::log($request, 'space.configured',
            "Espace {$space} configuré ({$target} tables)",
            'table', null);

        return response()->json([
            'space' => $space,
            'tables' => Table::where('restaurant_id', $restaurantId)
                ->where('space', $space)
                ->orderBy('number')
                ->get(),
        ]);
    }

      public function update(Request $request, Table $table)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);
        $this->ensureRole($request, ['admin', 'manager'], "Seuls l'administrateur et le gérant peuvent modifier une table.");

        $validated = $request->validate([
            'number' => [
                'sometimes',
                'string',
                'regex:/^[1-9][0-9]{0,2}$/',
                Rule::unique('tables', 'number')
                    ->where(fn ($q) => $q
                        ->where('restaurant_id', $request->user()->restaurant_id)
                        ->where('space', $table->space)
                        ->whereNull('deleted_at'))
                    ->ignore($table->id, 'id'),
            ],
            'capacity' => 'sometimes|integer|min:1|max:20',
            'x_position' => 'nullable|integer|min:0|max:2000',
            'y_position' => 'nullable|integer|min:0|max:2000',
        ], [
            'number.regex' => 'Le numéro doit être un nombre entier de 1 à 999.',
            'number.unique' => 'Ce numéro est déjà utilisé par une autre table de cet espace.',
        ]);

        $old = $table->only(['number', 'capacity']);
        $table->update($validated);

        LogService::log($request, 'table.updated',
            "Table {$table->number} modifiée",
            'table', $table->id, $old, $table->only(['number', 'capacity']));

        return response()->json($table);
    }

    public function destroy(Table $table, Request $request)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);
                $this->ensureRole($request, ['admin', 'manager'], "Seuls l'administrateur et le gérant peuvent supprimer une table.");

               // Une commande pas terminée bloque la suppression ; l'historique est conservé (archivage)
        if ($table->orders()->whereNotIn('status', ['paid', 'cancelled'])->exists()) {
            return response()->json([
                'message' => "Une commande de cette table n'est pas terminée : elle ne peut pas être supprimée.",
            ], 422);
        }

            // Seule une table libre se supprime
        if ($table->status !== 'free' || $table->current_order_id !== null) {
            return response()->json([
                'message' => 'Seule une table libre peut être supprimée.',
            ], 422);
        }

        $tableNumber = $table->number;
        $tableId = $table->id;
        // Supprimer la table
        $table->delete();

        // Enregistrer le journal uniquement après la suppression réussie
        LogService::log(
            $request,
            'table.deleted',
            "Table {$tableNumber} supprimée",
            'table',
            $tableId
        );

        return response()->json(null, 204);
    }

    public function updateStatus(Request $request, Table $table)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);
                $this->ensureRole($request, ['admin', 'manager', 'waiter'], "Seuls l'administrateur, le gérant et le serveur peuvent changer le statut d'une table.");
        $request->validate([
            'status' => 'required|in:free,occupied,reserved,dirty',
        ]);
                $request->validate([
            'number' => [
                'sometimes',
                'string',
                Rule::unique('tables', 'number')
                    ->where('restaurant_id', $request->user()->restaurant_id)
                    ->ignore($table->id, 'id'),
            ],
        ]);

        $old = $table->status;

        if ($old === $request->status) {
            return response()->json($table);
        }

                    // Une table devient occupée par une commande, jamais à la main
        if ($request->status === 'occupied') {
            return response()->json([
                'message' => 'Une table devient occupée par une commande, pas à la main.',
            ], 422);
        }

        // Tant qu'une commande est en cours, le statut suit la commande
        if ($table->current_order_id !== null) {
            return response()->json([
                'message' => 'Cette table a une commande en cours : son statut ne peut pas être changé à la main.',
            ], 422);
        }

        $table->update(['status' => $request->status]);

        LogService::log($request, 'table.status_changed',
            "Table {$table->number} : {$old} → {$request->status}",
            'table', $table->id,
            ['status' => $old], ['status' => $request->status]);

        $this->tryBroadcast(fn () => event(new TableStatusChanged(
            restaurantId: $table->restaurant_id,
            tableId: $table->id,
            number: $table->number,
            status: $table->status,
            currentOrderId: $table->current_order_id,
        )));

        return response()->json($table);
    }

    public function layout(Request $request)
    {
        $tables = Table::where('restaurant_id', $request->user()->restaurant_id)
            ->orderBy('number')
            ->get();

        return response()->json($tables);
    }

    public function updateLayout(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            "Seuls l'administrateur et le gérant peuvent déplacer les tables."
        );

        $validated = $request->validate([
            'tables' => 'required|array|min:1|max:50',
            'tables.*.id' => 'required|uuid',
            'tables.*.x_position' => 'required|integer|min:0|max:2000',
            'tables.*.y_position' => 'required|integer|min:0|max:2000',
        ]);

        $restaurantId = $request->user()->restaurant_id;

        // 1) Vérifier que toutes les tables appartiennent au restaurant
        $tableIds = collect($validated['tables'])->pluck('id')->all();
        $existing = Table::where('restaurant_id', $restaurantId)
            ->whereIn('id', $tableIds)
            ->pluck('id')
            ->all();

        if (count($existing) !== count(array_unique($tableIds))) {
            return response()->json([
                'message' => 'Une ou plusieurs tables sont introuvables.',
            ], 422);
        }

        // 2) Transaction : tout ou rien
        DB::transaction(function () use ($validated, $restaurantId) {
            foreach ($validated['tables'] as $entry) {
                Table::where('id', $entry['id'])
                    ->where('restaurant_id', $restaurantId)
                    ->update([
                        'x_position' => $entry['x_position'],
                        'y_position' => $entry['y_position'],
                    ]);
            }
        });

        LogService::log($request, 'tables.layout_updated',
            'Layout mis à jour ('.count($validated['tables']).' tables)',
            'table', null);
        $this->tryBroadcast(fn () => broadcast(new TableLayoutChanged(
            restaurantId: $restaurantId,
            action: 'moved',
            tableId: null,
            data: ['tables' => $validated['tables']],
            triggeredBy: $request->user()->id,
            triggeredByName: $request->user()->name,
        ))->toOthers());

        return response()->json(['success' => true, 'updated' => count($validated['tables'])]);
    }

    public function rotate(Request $request, Table $table)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);

        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'waiter'], true),
            403,
            "Seuls l'administrateur, le gérant et le serveur peuvent pivoter une table."
        );

        $validated = $request->validate([
            'rotation' => 'required|integer|in:0,90',
        ]);

        $old = $table->rotation;
        $table->update(['rotation' => $validated['rotation']]);

        LogService::log($request, 'table.rotated',
            "Table {$table->number} pivotée : {$old}° → {$validated['rotation']}°",
            'table', $table->id,
            ['rotation' => $old], ['rotation' => $validated['rotation']]);
        $this->tryBroadcast(fn () => broadcast(new TableLayoutChanged(
            restaurantId: $request->user()->restaurant_id,
            action: 'rotated',
            tableId: $table->id,
            data: ['rotation' => $table->rotation],
            triggeredBy: $request->user()->id,
            triggeredByName: $request->user()->name,
        ))->toOthers());

        return response()->json($table);

    }

    public function updateModel(Request $request, Table $table)
    {
        $this->ensureTableBelongsToRestaurant($request, $table);

        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            "Seuls l'administrateur et le gérant peuvent modifier le modèle d'une table."
        );

        $validated = $request->validate([
            'shape' => ['required', 'string', 'in:round,square,rectangle,banquette,oval'],
            'size_label' => ['required', 'string', 'max:30'],
        ]);

        $old = $table->only(['shape', 'size_label']);
        $table->update([
            'shape' => $validated['shape'],
            'size_label' => $validated['size_label'],
        ]);

        LogService::log($request, 'table.model_changed',
            "Modèle de la table {$table->number} : {$validated['shape']} {$validated['size_label']}",
            'table', $table->id, $old, $table->only(['shape', 'size_label']));
        $this->tryBroadcast(fn () => broadcast(new TableLayoutChanged(
            restaurantId: $request->user()->restaurant_id,
            action: 'model_changed',
            tableId: $table->id,
            data: [
                'shape' => $table->shape,
                'size_label' => $table->size_label,
            ],
            triggeredBy: $request->user()->id,
            triggeredByName: $request->user()->name,
        ))->toOthers());

        return response()->json($table);
    }
}
