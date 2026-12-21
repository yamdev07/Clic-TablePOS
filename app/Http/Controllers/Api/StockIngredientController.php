<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\StockRecipeLine;
use App\Services\LogService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StockIngredientController extends Controller
{
    private const ROLES = ['admin', 'manager'];

    private function ensureRole(Request $request, string $message): void
    {
        abort_unless(in_array($request->user()->role, self::ROLES, true), 403, $message);
    }

    private function trimName(Request $request): void
    {
        $name = $request->input('name');

        if (is_string($name)) {
            $request->merge(['name' => trim($name)]);
        }
    }

    private function nameRule(Request $request, ?StockIngredient $ingredient = null)
    {
        $rule = Rule::unique('stock_ingredients', 'name')->where(
            fn ($q) => $q
                ->where('restaurant_id', $request->user()->restaurant_id)
                ->whereNull('deleted_at')
        );

        return $ingredient ? $rule->ignore($ingredient->id, 'id') : $rule;
    }

    private function messages(): array
    {
        return [
            'name.required' => "Le nom de l'ingrédient est obligatoire.",
            'name.max' => 'Le nom ne peut pas dépasser 100 caractères.',
            'name.unique' => 'Un ingrédient porte déjà ce nom.',
            'unit.required' => "L'unité de mesure est obligatoire.",
            'unit.in' => "Cette unité n'existe pas.",
            'quantity.numeric' => 'La quantité doit être un nombre.',
            'quantity.min' => 'La quantité ne peut pas être négative.',
            'quantity.max' => 'La quantité est trop grande.',
            'min_threshold.required' => "Le seuil d'alerte est obligatoire.",
            'min_threshold.numeric' => "Le seuil d'alerte doit être un nombre.",
            'min_threshold.min' => "Le seuil d'alerte ne peut pas être négatif.",
            'min_threshold.max' => "Le seuil d'alerte est trop grand.",
        ];
    }

      public function index(Request $request)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent consulter le stock.");

        $restaurantId = $request->user()->restaurant_id;

        $ingredients = StockIngredient::where('restaurant_id', $restaurantId)
            ->orderBy('name')
            ->get();

        $lines = StockRecipeLine::where('restaurant_id', $restaurantId)
            ->get()
            ->groupBy('stock_ingredient_id');

        $data = $ingredients->map(function (StockIngredient $ingredient) use ($lines) {
            $linked = $lines->get($ingredient->id, collect());

            $preparations = $linked->map(fn (StockRecipeLine $line) => $line->quantity > 0
                ? (int) floor(round(max(0, $ingredient->quantity) / $line->quantity, 6))
                : 0);

            return array_merge($ingredient->toArray(), [
                'recipes_count' => $linked->count(),
                'preparations_min' => $preparations->isEmpty() ? null : $preparations->min(),
                'preparations_max' => $preparations->isEmpty() ? null : $preparations->max(),
            ]);
        });

        return response()->json(['data' => $data->values()]);
    }

    public function store(Request $request, StockService $stock)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent créer un ingrédient.");
        $this->trimName($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', $this->nameRule($request)],
            'category' => ['nullable', 'string', 'max:60'],
            'unit' => ['required', Rule::in(StockIngredient::UNITS)],
            'quantity' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'min_threshold' => ['required', 'numeric', 'min:0', 'max:999999'],
            'preferred_supplier' => ['nullable', 'string', 'max:100'],
        ], $this->messages());

        $ingredient = DB::transaction(function () use ($request, $validated, $stock) {
            $ingredient = StockIngredient::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $request->user()->restaurant_id,
                'name' => $validated['name'],
                'category' => $validated['category'] ?? null,
                'unit' => $validated['unit'],
                'quantity' => 0,
                'min_threshold' => round((float) $validated['min_threshold'], 3),
                'preferred_supplier' => $validated['preferred_supplier'] ?? null,
            ]);

            $initial = round((float) ($validated['quantity'] ?? 0), 3);

            if ($initial > 0) {
                $stock->applyMovement(
                    $ingredient,
                    StockMovement::TYPE_RESTOCK,
                    $initial,
                    $request->user(),
                    ['note' => 'Stock initial à la création']
                );
            }

            return $ingredient;
        });
                $stock->syncAlert($ingredient->fresh());

        LogService::log($request, 'stock.ingredient_created',
            "Ingrédient « {$ingredient->name} » créé ({$ingredient->quantity} {$ingredient->unit})",
            'stock_ingredient', $ingredient->id);

        return response()->json($ingredient, 201);
    }

    public function update(Request $request, StockIngredient $ingredient)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent modifier un ingrédient.");
        $this->trimName($request);

        // L'unité et la quantité ne se modifient pas ici : le stock bouge par ravitaillement ou ajustement.
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', $this->nameRule($request, $ingredient)],
            'category' => ['sometimes', 'nullable', 'string', 'max:60'],
            'min_threshold' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999'],
            'preferred_supplier' => ['sometimes', 'nullable', 'string', 'max:100'],
        ], $this->messages());

        $old = $ingredient->only(['name', 'category', 'min_threshold', 'preferred_supplier']);
               $ingredient->update($validated);
        app(StockService::class)->syncAlert($ingredient->fresh());

        LogService::log($request, 'stock.ingredient_updated',
            "Ingrédient « {$ingredient->name} » modifié",
            'stock_ingredient', $ingredient->id,
            $old, $ingredient->only(['name', 'category', 'min_threshold', 'preferred_supplier']));

        return response()->json($ingredient->fresh());
    }

    public function destroy(Request $request, StockIngredient $ingredient)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent supprimer un ingrédient.");

        $id = $ingredient->id;
        $name = $ingredient->name;

        // Archivage : la ligne reste, l'historique des mouvements garde le nom de l'ingrédient.
        DB::transaction(function () use ($ingredient, $id) {
            $ingredient->delete();
                       DB::table('stock_recipe_lines')->where('stock_ingredient_id', $id)->delete();
            DB::table('stock_alerts')->where('stock_ingredient_id', $id)->delete();
        });

        LogService::log($request, 'stock.ingredient_deleted',
            "Ingrédient « {$name} » supprimé",
            'stock_ingredient', $id);

        return response()->json(null, 204);
    }
}
