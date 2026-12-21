<?php

namespace App\Services;

use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StockService
{
    /**
     * Applique un mouvement au stock d'un ingrédient et l'inscrit dans l'historique.
     * Le stock ne descend jamais sous 0 : le mouvement enregistre la variation réellement appliquée.
     *
     * $extra accepte : date, supplier, note, adjustment_reason, order_id, order_number.
     */
    public function applyMovement(
        StockIngredient $ingredient,
        string $type,
        float $delta,
        ?User $actor,
        array $extra = []
    ): StockMovement {
        return DB::transaction(function () use ($ingredient, $type, $delta, $actor, $extra) {
            $locked = StockIngredient::whereKey($ingredient->id)->lockForUpdate()->firstOrFail();

            $before = round((float) $locked->quantity, 3);
            $after = max(0.0, round($before + $delta, 3));
            $applied = round($after - $before, 3);

            $changes = ['quantity' => $after];

            if ($type === StockMovement::TYPE_RESTOCK && $applied > 0) {
                $changes['last_restocked_at'] = now();

                if (! empty($extra['supplier'])) {
                    $changes['preferred_supplier'] = $extra['supplier'];
                }
            }

            $locked->update($changes);

            $movement = StockMovement::create([
                'restaurant_id' => $locked->restaurant_id,
                'stock_ingredient_id' => $locked->id,
                'ingredient_name' => $locked->name,
                'unit' => $locked->unit,
                'type' => $type,
                'delta' => $applied,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'order_id' => $extra['order_id'] ?? null,
                'order_number' => $extra['order_number'] ?? null,
                'adjustment_reason' => $extra['adjustment_reason'] ?? null,
                'supplier' => $extra['supplier'] ?? null,
                'note' => $extra['note'] ?? null,
                'user_id' => $actor?->id,
                'performed_by' => $actor?->name,
                'performed_by_role' => $actor?->role,
                'movement_date' => $extra['date'] ?? now()->toDateString(),
            ]);

            $ingredient->refresh();

            return $movement;
        });
    }
}
