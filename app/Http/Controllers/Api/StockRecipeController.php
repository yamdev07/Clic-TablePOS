<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\StockRecipeLine;
use App\Services\LogService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StockRecipeController extends Controller
{
    private const ROLES = ['admin', 'manager'];

    private function ensureRole(Request $request, string $message): void
    {
        abort_unless(in_array($request->user()->role, self::ROLES, true), 403, $message);
    }

    /** Regroupe les lignes par plat et calcule le nombre de portions que le stock permet encore. */
    private function recipes(Collection $lines): array
    {
        return $lines
            ->filter(fn (StockRecipeLine $line) => $line->ingredient !== null)
            ->groupBy('menu_item_id')
            ->map(function (Collection $group, string $menuItemId) {
                $portions = $group
                    ->map(fn (StockRecipeLine $line) => $line->quantity > 0
                        ? (int) floor(round(max(0, $line->ingredient->quantity) / $line->quantity, 6))
                        : 0)
                    ->min();

                return [
                    'menu_item_id' => $menuItemId,
                    'max_portions' => $portions,
                    'lines' => $group
                        ->sortBy(fn (StockRecipeLine $line) => $line->ingredient->name)
                        ->map(fn (StockRecipeLine $line) => [
                            'stock_ingredient_id' => $line->stock_ingredient_id,
                            'ingredient_name' => $line->ingredient->name,
                            'unit' => $line->ingredient->unit,
                            'quantity' => $line->quantity,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    public function index(Request $request)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent consulter les recettes.");

        $lines = StockRecipeLine::where('restaurant_id', $request->user()->restaurant_id)
            ->with('ingredient')
            ->get();

        return response()->json(['data' => $this->recipes($lines)]);
    }

    public function update(Request $request, MenuItem $item)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent modifier une recette.");

        $restaurantId = $request->user()->restaurant_id;

        $validated = $request->validate([
            'lines' => ['present', 'array', 'max:30'],
            'lines.*.stock_ingredient_id' => [
                'required',
                'uuid',
                'distinct',
                Rule::exists('stock_ingredients', 'id')->where(
                    fn ($q) => $q->where('restaurant_id', $restaurantId)->whereNull('deleted_at')
                ),
            ],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ], [
            'lines.present' => 'La liste des ingrédients est obligatoire.',
            'lines.array' => 'La liste des ingrédients est invalide.',
            'lines.max' => 'Une recette ne peut pas contenir plus de 30 ingrédients.',
            'lines.*.stock_ingredient_id.required' => 'Choisissez un ingrédient.',
            'lines.*.stock_ingredient_id.uuid' => 'Ingrédient invalide.',
            'lines.*.stock_ingredient_id.distinct' => "Un ingrédient ne peut apparaître qu'une fois dans la recette.",
            'lines.*.stock_ingredient_id.exists' => "Cet ingrédient n'existe pas dans votre stock.",
            'lines.*.quantity.required' => 'La quantité par plat est obligatoire.',
            'lines.*.quantity.numeric' => 'La quantité doit être un nombre.',
            'lines.*.quantity.gt' => 'La quantité par plat doit être supérieure à 0.',
            'lines.*.quantity.max' => 'La quantité est trop grande.',
        ]);

        DB::transaction(function () use ($item, $restaurantId, $validated) {
            StockRecipeLine::where('restaurant_id', $restaurantId)
                ->where('menu_item_id', $item->id)
                ->delete();

            foreach ($validated['lines'] as $line) {
                StockRecipeLine::create([
                    'id' => (string) Str::uuid(),
                    'restaurant_id' => $restaurantId,
                    'menu_item_id' => $item->id,
                    'stock_ingredient_id' => $line['stock_ingredient_id'],
                    'quantity' => round((float) $line['quantity'], 3),
                ]);
            }
        });

        $count = count($validated['lines']);

        LogService::log($request, 'stock.recipe_updated',
            "Fiche technique de « {$item->name} » mise à jour ({$count} ingrédient".($count > 1 ? 's' : '').')',
            'stock_recipe', $item->id);

        $lines = StockRecipeLine::where('restaurant_id', $restaurantId)
            ->where('menu_item_id', $item->id)
            ->with('ingredient')
            ->get();

        return response()->json(
            $this->recipes($lines)[0] ?? ['menu_item_id' => $item->id, 'max_portions' => null, 'lines' => []]
        );
    }
}
