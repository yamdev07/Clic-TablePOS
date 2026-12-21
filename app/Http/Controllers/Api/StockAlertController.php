<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockAlert;
use App\Models\StockRecipeLine;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockAlertController extends Controller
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

    private function message(StockAlert $alert, ?int $preparations): string
    {
        $name = $alert->ingredient?->name ?? 'Ingrédient';
        $unit = $alert->ingredient?->unit ?? '';

        if ($alert->status === 'out') {
            return "Rupture de stock – {$name} : 0 {$unit} disponible en cuisine. Ravitaillement urgent requis.";
        }

        $quantity = $this->format($alert->remaining_quantity);
        $left = $preparations === null
            ? ''
            : " ({$preparations} préparation".($preparations > 1 ? 's' : '').' restante'.($preparations > 1 ? 's' : '').')';

        return "Alerte stock bas – {$name} : il reste {$quantity} {$unit} en cuisine{$left}. Pensez à planifier le ravitaillement.";
    }

    public function index(Request $request, StockService $stock)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent consulter les alertes de stock.");

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['active', 'unread', 'resolved'])],
        ], [
            'status.in' => 'Filtre inconnu.',
        ]);

        $filter = $validated['status'] ?? 'active';
        $restaurantId = $request->user()->restaurant_id;
        $base = fn () => StockAlert::where('restaurant_id', $restaurantId);

        $counts = [
            'active' => $base()->whereNull('resolved_at')->count(),
            'unread' => $base()->whereNull('resolved_at')->where('is_read', false)->count(),
            'resolved' => $base()->whereNotNull('resolved_at')->count(),
        ];

        $query = $base()->with('ingredient')->orderByDesc('created_at')->orderByDesc('id');

        if ($filter === 'resolved') {
            $query->whereNotNull('resolved_at')->limit(100);
        } elseif ($filter === 'unread') {
            $query->whereNull('resolved_at')->where('is_read', false);
        } else {
            $query->whereNull('resolved_at');
        }

        $alerts = $query->get();

        $lines = StockRecipeLine::where('restaurant_id', $restaurantId)->get()->groupBy('stock_ingredient_id');

        $data = $alerts->map(function (StockAlert $alert) use ($lines, $stock) {
            $ingredient = $alert->ingredient;
            $preparations = $ingredient === null
                ? null
                : $stock->remainingPreparations((float) $ingredient->quantity, $lines->get($alert->stock_ingredient_id, collect()));

            return [
                'id' => $alert->id,
                'stock_ingredient_id' => $alert->stock_ingredient_id,
                'ingredient_name' => $ingredient?->name,
                'unit' => $ingredient?->unit,
                'status' => $alert->status,
                'remaining_quantity' => $alert->remaining_quantity,
                'min_threshold' => $alert->min_threshold,
                'preparations_left' => $preparations,
                'message' => $this->message($alert, $preparations),
                'is_read' => $alert->is_read,
                'resolved_at' => $alert->resolved_at,
                'created_at' => $alert->created_at,
                'updated_at' => $alert->updated_at,
            ];
        });

        return response()->json(['data' => $data->values(), 'counts' => $counts]);
    }

    public function markRead(Request $request, StockAlert $alert)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent gérer les alertes de stock.");

        $alert->update(['is_read' => true]);

        return response()->json(['success' => true]);
    }

    public function readAll(Request $request)
    {
        $this->ensureRole($request, "Seuls l'administrateur et le gérant peuvent gérer les alertes de stock.");

        $updated = StockAlert::where('restaurant_id', $request->user()->restaurant_id)
            ->whereNull('resolved_at')
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json(['updated' => $updated]);
    }
}
