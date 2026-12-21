<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockIngredient;
use App\Models\StockMovement;
use App\Models\StockRecipeLine;
use App\Models\User;
use Illuminate\Support\Collection;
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

    /**
     * Déduit du stock les ingrédients d'une commande lancée en cuisine, d'après les fiches techniques.
     * Une commande n'est déduite qu'une seule fois (orders.stock_deducted_at).
     * Les plats déjà en rupture sur la commande sont exclus. Ne bloque jamais : le stock plafonne à 0.
     *
     * @return Collection<int, StockMovement>
     */
    public function deductForOrder(Order $order, ?User $actor): Collection
    {
        return DB::transaction(function () use ($order, $actor) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->stock_deducted_at !== null) {
                return collect();
            }

            $portions = OrderItem::where('order_id', $locked->id)
                ->whereNull('out_of_stock_at')
                ->whereNotNull('menu_item_id')
                ->get()
                ->groupBy('menu_item_id')
                ->map(fn (Collection $items) => (int) $items->sum('quantity'));

            $needs = [];

            if ($portions->isNotEmpty()) {
                $lines = StockRecipeLine::where('restaurant_id', $locked->restaurant_id)
                    ->whereIn('menu_item_id', $portions->keys()->all())
                    ->get();

                foreach ($lines as $line) {
                    $needs[$line->stock_ingredient_id] = round(
                        ($needs[$line->stock_ingredient_id] ?? 0) + $line->quantity * $portions[$line->menu_item_id],
                        3
                    );
                }
            }

            $movements = collect();

            foreach ($needs as $ingredientId => $needed) {
                if ($needed <= 0) {
                    continue;
                }

                $ingredient = StockIngredient::where('restaurant_id', $locked->restaurant_id)->find($ingredientId);

                if ($ingredient === null) {
                    continue;
                }

                $movements->push($this->applyMovement(
                    $ingredient,
                    StockMovement::TYPE_KITCHEN,
                    -$needed,
                    $actor,
                    [
                        'order_id' => $locked->id,
                        'order_number' => $locked->order_number,
                        'note' => 'Déduction automatique au lancement de la préparation',
                    ]
                ));
            }

            Order::whereKey($locked->id)->update(['stock_deducted_at' => now()]);

            return $movements;
        });
    }
}
