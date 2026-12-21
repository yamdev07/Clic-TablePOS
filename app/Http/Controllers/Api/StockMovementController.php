<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Services\LogService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockMovementController extends Controller
{
    private const ROLES = ['admin', 'manager'];

    private function ensureRole(Request $request, string $message): void
    {
        abort_unless(in_array($request->user()->role, self::ROLES, true), 403, $message);
    }

    private function format(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', ' '), '0'), ',');
    }

    public function index(Request $request)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent consulter les mouvements de stock.");

        $validated = $request->validate([
            'type' => ['nullable', Rule::in([
                StockMovement::TYPE_RESTOCK,
                StockMovement::TYPE_KITCHEN,
                StockMovement::TYPE_ADJUSTMENT,
            ])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'type.in' => 'Type de mouvement inconnu.',
            'search.max' => 'La recherche est trop longue.',
            'per_page.integer' => 'Le nombre de lignes par page est invalide.',
            'per_page.min' => 'Le nombre de lignes par page est invalide.',
            'per_page.max' => 'Le nombre de lignes par page est limité à 100.',
        ]);

        $query = StockMovement::where('restaurant_id', $request->user()->restaurant_id);

        if (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        $term = trim((string) ($validated['search'] ?? ''));

        if ($term !== '') {
            $like = "%{$term}%";

            $query->where(function ($q) use ($like) {
                $q->where('ingredient_name', 'like', $like)
                    ->orWhere('order_number', 'like', $like)
                    ->orWhere('supplier', 'like', $like)
                    ->orWhere('note', 'like', $like)
                    ->orWhere('performed_by', 'like', $like);
            });
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 30);

        return response()->json([
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function restock(Request $request, StockIngredient $ingredient, StockService $stock)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent enregistrer un ravitaillement.");

        $validated = $request->validate([
            'quantity' => ['bail', 'required', 'numeric', 'gt:0', 'max:999999'],
            'date' => ['bail', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'supplier' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'quantity.required' => 'La quantité est obligatoire.',
            'quantity.numeric' => 'La quantité doit être un nombre.',
            'quantity.gt' => 'La quantité doit être supérieure à 0.',
            'quantity.max' => 'La quantité est trop grande.',
            'date.date_format' => 'La date doit être au format AAAA-MM-JJ.',
            'date.before_or_equal' => 'La date ne peut pas être dans le futur.',
            'supplier.max' => 'Le nom du fournisseur est trop long.',
            'note.max' => 'La note est trop longue.',
        ]);

        $quantity = round((float) $validated['quantity'], 3);

        abort_if($quantity <= 0, 422, 'La quantité est trop petite.');

        $movement = $stock->applyMovement(
            $ingredient,
            StockMovement::TYPE_RESTOCK,
            $quantity,
            $request->user(),
            [
                'date' => $validated['date'] ?? null,
                'supplier' => $validated['supplier'] ?? null,
                'note' => $validated['note'] ?? null,
            ]
        );

        LogService::log($request, 'stock.restocked',
            "Ravitaillement : +{$this->format($quantity)} {$ingredient->unit} de « {$ingredient->name} » (stock : {$this->format($movement->quantity_after)} {$ingredient->unit})",
            'stock_ingredient', $ingredient->id);

        return response()->json([
            'ingredient' => $ingredient->fresh(),
            'movement' => $movement,
        ], 201);
    }

    public function adjust(Request $request, StockIngredient $ingredient, StockService $stock)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent ajuster le stock.");

        $validated = $request->validate([
            'direction' => ['bail', 'required', Rule::in(['remove', 'add'])],
            'quantity' => ['bail', 'required', 'numeric', 'gt:0', 'max:999999'],
            'reason' => ['bail', 'required', Rule::in(StockMovement::ADJUSTMENT_REASONS)],
            'date' => ['bail', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'direction.required' => 'Choisissez le sens du mouvement.',
            'direction.in' => 'Sens invalide.',
            'quantity.required' => 'La quantité est obligatoire.',
            'quantity.numeric' => 'La quantité doit être un nombre.',
            'quantity.gt' => 'La quantité doit être supérieure à 0.',
            'quantity.max' => 'La quantité est trop grande.',
            'reason.required' => 'Choisissez un motif.',
            'reason.in' => "Ce motif n'existe pas.",
            'date.date_format' => 'La date doit être au format AAAA-MM-JJ.',
            'date.before_or_equal' => 'La date ne peut pas être dans le futur.',
            'note.max' => 'La note est trop longue.',
        ]);

        $quantity = round((float) $validated['quantity'], 3);

        abort_if($quantity <= 0, 422, 'La quantité est trop petite.');

        if ($validated['direction'] === 'remove') {
            abort_if((float) $ingredient->quantity <= 0, 422, 'Le stock de cet ingrédient est déjà à 0.');
        }

        $movement = $stock->applyMovement(
            $ingredient,
            StockMovement::TYPE_ADJUSTMENT,
            $validated['direction'] === 'remove' ? -$quantity : $quantity,
            $request->user(),
            [
                'adjustment_reason' => $validated['reason'],
                'date' => $validated['date'] ?? null,
                'note' => $validated['note'] ?? null,
            ]
        );

        $sign = $movement->delta >= 0 ? '+' : '';

        LogService::log($request, 'stock.adjusted',
            "Ajustement ({$validated['reason']}) : « {$ingredient->name} » {$sign}{$this->format($movement->delta)} {$ingredient->unit} (stock : {$this->format($movement->quantity_after)} {$ingredient->unit})",
            'stock_ingredient', $ingredient->id);

        return response()->json([
            'ingredient' => $ingredient->fresh(),
            'movement' => $movement,
        ], 201);
    }
}
