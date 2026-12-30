<?php

namespace App\Http\Controllers\Api;

use App\Events\KitchenOrderUpdated;
use App\Events\MenuItemOutOfStock;
use App\Events\OutOfStockReported;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\LogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MenuController extends Controller
{
    private function ensureMenuItemBelongsToRestaurant(Request $request, MenuItem $item): void
    {
        abort_unless(
            (string) $item->restaurant_id === (string) $request->user()->restaurant_id,
            404
        );
    }
        private function ensureCanDeclareRupture(Request $request): void
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'kitchen'], true),
            403,
            "Seuls le cuisinier, le gérant et l'administrateur peuvent signaler une rupture."
        );
    }

    private function ensureCanRestock(Request $request): void
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            "Seuls le gérant et l'administrateur peuvent remettre un plat en vente."
        );
    }
        private function ensureCanManageMenu(Request $request): void
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager'], true),
            403,
            "Seuls le gérant et l'administrateur peuvent modifier le menu."
        );
    }

    public function index(Request $request)
    {
        $restaurantId = $request->user()->restaurant_id;

        $request->validate([
            'orders_count_period' => 'nullable|in:30,all',
        ]);
        $period = $request->input('orders_count_period', '30');

        // 1 requête agrégée : nombre de commandes par plat sur la période
        $countQuery = OrderItem::query()
            ->selectRaw('menu_item_id, COUNT(DISTINCT order_id) as orders_count')
            ->whereHas('order', function ($q) use ($restaurantId, $period) {
                $q->where('restaurant_id', $restaurantId)
                    ->where('status', '!=', 'cancelled');

                if ($period === '30') {
                    $q->where('created_at', '>=', now()->subDays(30));
                }
            })
            ->groupBy('menu_item_id');

        $ordersCountByItem = $countQuery->pluck('orders_count', 'menu_item_id');

                $categories = Category::with(['menuItems' => function ($q) {
            $q->where('is_active', true)
                ->select(
                    'id', 'category_id', 'restaurant_id', 'name', 'description',
                    'price', 'preparation_time', 'is_available', 'display_order',
                    'out_of_stock_at', 'out_of_stock_reason', 'out_of_stock_by', 'image'
                )
                ->with('outOfStockBy:id,name')
                ->orderBy('display_order');
        }])
            ->where('restaurant_id', $restaurantId)
            ->where('is_active', true)
           ->select('id', 'restaurant_id', 'menu_space_id', 'name', 'slug', 'icon', 'color', 'display_order')
            ->orderBy('display_order')
            ->get();

        $categories->each(function (Category $category) use ($ordersCountByItem) {
            $category->menuItems->each(function (MenuItem $item) use ($ordersCountByItem) {
                $item->setAttribute('orders_count', (int) ($ordersCountByItem[$item->id] ?? 0));
                $item->setAttribute('image_url', $item->image ? Storage::disk('public')->url($item->image) : null);
            });
        });

        return response()->json($categories);
    }

    public function show(Request $request, MenuItem $item)
    {
        $this->ensureMenuItemBelongsToRestaurant($request, $item);

        $item->load(['category', 'options' => function ($q) {
            $q->orderBy('type')->orderBy('display_order')->orderBy('name');
        }]);

        return response()->json($item);
    }

    public function store(Request $request)
    {
          $this->ensureCanManageMenu($request);
        $request->validate([
            'name' => 'required|string',
            'description' => 'nullable|string',
            'price' => 'required|integer|min:0',
            'preparation_time' => 'nullable|integer|min:1|max:240',
            'category_id' => ['nullable', $this->ownCategory($request)],
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        $imagePath = $request->hasFile('image')
            ? $request->file('image')->store("menu-items/{$request->user()->restaurant_id}", 'public')
            : null;

        $item = MenuItem::create([
            'id' => (string) Str::uuid(),
            'restaurant_id' => $request->user()->restaurant_id,
            'category_id' => $request->category_id,
             'name' => $request->name,
            'description' => $request->description,
            'image' => $imagePath,
            'price' => $request->price,
            'preparation_time' => $request->preparation_time ?? 15,
            'is_available' => true,
            'is_active' => true,
        ]);

        LogService::log($request, 'menu.item_created',
            "Article \"{$item->name}\" ajouté au menu ({$item->price} FCFA)",
            'menu_item', $item->id);

        return response()->json($item, 201);
    }

      public function update(Request $request, MenuItem $item)
    {
        $this->ensureMenuItemBelongsToRestaurant($request, $item);
        $this->ensureCanManageMenu($request);

        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'price' => 'sometimes|required|integer|min:0',
            'category_id' => ['sometimes', 'nullable', $this->ownCategory($request)],
            'preparation_time' => 'sometimes|integer|min:1|max:240',
            'image' => 'sometimes|image|mimes:jpg,jpeg,png,webp|max:2048',
            'options' => 'nullable|array',
            'options.*.type' => 'required|in:required_single,optional_single,optional_multi',
            'options.*.name' => 'required|string|max:100',
            'options.*.price_delta' => 'required|integer|min:0',
            'options.*.linked_menu_item_id' => 'nullable|uuid|exists:menu_items,id',
        ]);

        $old = $item->only(['name', 'price']);
        $oldImage = $item->image;

        $data = $request->only(['name', 'price', 'category_id', 'description', 'preparation_time']);

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')
                ->store("menu-items/{$item->restaurant_id}", 'public');
        }

        $item->update($data);

        // L'ancienne image n'est supprimée qu'après l'enregistrement de la nouvelle
        if (isset($data['image']) && $oldImage) {
            Storage::disk('public')->delete($oldImage);
        }

        if ($request->has('options')) {
            $this->syncOptions($request, $item, $request->input('options', []));
        }

        LogService::log($request, 'menu.item_updated',
            "Article \"{$item->name}\" modifié",
            'menu_item', $item->id, $old, $item->only(['name', 'price']));

        $fresh = $item->fresh()->load('options');
        $fresh->setAttribute('image_url', $fresh->image ? Storage::disk('public')->url($fresh->image) : null);

        return response()->json($fresh);
    }

    /**
     * Remplace les options d'un plat.
     * Valide la règle métier : un plat dans les catégories "plats-principaux" ou "grillades"
     * doit avoir au moins une option required_single.
     */
    private function syncOptions(Request $request, MenuItem $item, array $options): void
    {
        $categorySlug = $item->category?->slug;
        $requiresPiment = in_array($categorySlug, ['plats-principaux', 'grillades'], true);

        if ($requiresPiment) {
            $hasRequired = collect($options)->contains(fn ($opt) => $opt['type'] === 'required_single');
            if (! $hasRequired) {
                abort(response()->json([
                    'message' => "Un plat dans la catégorie \"{$item->category->name}\" doit avoir au moins une option obligatoire (par exemple : Pimenté / Non pimenté).",
                ], 422));
            }
        }

        $item->options()->delete();

        foreach ($options as $index => $opt) {
            $item->options()->create([
                'id' => (string) Str::uuid(),
                'type' => $opt['type'],
                'name' => $opt['name'],
                'price_delta' => $opt['price_delta'] ?? 0,
                'linked_menu_item_id' => $opt['linked_menu_item_id'] ?? null,
                'display_order' => $index,
                'is_available' => true,
            ]);
        }
    }

    public function destroy(MenuItem $item, Request $request)
    {
         $this->ensureMenuItemBelongsToRestaurant($request, $item);
        $this->ensureCanManageMenu($request);

        $itemName = $item->name;
        $itemId = $item->id;

                $outcome = DB::transaction(function () use ($item) {
            $orderIds = $item->orderItems()
                ->pluck('order_id')
                ->unique()
                ->values();

            $orders = Order::whereIn('id', $orderIds)
                ->lockForUpdate()
                ->get();

            // Une commande en cours (cuisine, prête, servie mais pas encaissée) bloque la suppression
            if ($orders->contains(fn ($order) => in_array($order->status, ['in_progress', 'ready', 'served'], true))) {
                return false;
            }

            // Commandes pas encore lancées : le plat en est retiré
            foreach ($orders->where('status', 'open') as $order) {
                $order->items()
                    ->where('menu_item_id', $item->id)
                    ->delete();

                $order->recalculate();
            }

            // Des commandes payées ou annulées l'utilisent encore : on l'archive, l'historique reste intact
            if ($item->orderItems()->exists()) {
                $item->update(['is_active' => false, 'is_available' => false]);

                return 'archived';
            }

            $item->delete();

            return 'deleted';
        });

        if ($outcome === false) {
            return response()->json([
                'message' => 'Impossible de supprimer cet article : il est utilisé dans une commande en cours (en cuisine, prête ou servie et pas encore encaissée).',
            ], 422);
        }

        LogService::log(
            $request,
            'menu.item_deleted',
            "Article \"{$itemName}\" supprimé du menu",
            'menu_item',
            $itemId
        );

        return response()->json(null, 204);
    }

    /** La catégorie doit appartenir au restaurant de l'utilisateur. */
    private function ownCategory(Request $request)
    {
        return Rule::exists('categories', 'id')->where('restaurant_id', $request->user()->restaurant_id);
    }

     public function toggleAvailability(MenuItem $item, Request $request)
    {
        $this->ensureMenuItemBelongsToRestaurant($request, $item);
        $this->ensureCanManageMenu($request);
               $available = ! $item->is_available;

        // Remettre un plat en vente efface aussi la rupture déclarée : sinon l'état serait incohérent
        $item->update($available
            ? ['is_available' => true, 'out_of_stock_at' => null, 'out_of_stock_reason' => null, 'out_of_stock_by' => null]
            : ['is_available' => false]);

        $state = $item->is_available ? 'disponible' : 'indisponible';
        LogService::log($request, 'menu.availability_changed',
            "Article \"{$item->name}\" marqué {$state}",
            'menu_item', $item->id);

        return response()->json($item);
    }

       public function markOutOfStock(Request $request, MenuItem $item)
    {
        $this->ensureMenuItemBelongsToRestaurant($request, $item);
        $this->ensureCanDeclareRupture($request);

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
        ]);

        $result = DB::transaction(function () use ($request, $item, $validated) {
            // Verrous dans le même ordre que la cuisine : commandes, plats, puis menu

            // 1. Commandes envoyées, pas encore lancées : le serveur doit les modifier ou les annuler
            $sentOrders = Order::where('restaurant_id', $item->restaurant_id)
                ->where('status', 'open')
                ->whereNotNull('confirmed_at')
                ->whereHas('items', fn ($q) => $q->where('menu_item_id', $item->id))
                ->with('table')
                ->lockForUpdate()
                ->get();

            // 2. Commandes déjà lancées : seuls les plats pas encore commencés sont barrés
            $launchedOrders = Order::where('restaurant_id', $item->restaurant_id)
                ->where('status', 'in_progress')
                ->whereHas('items', fn ($q) => $q->where('menu_item_id', $item->id)
                    ->where('kitchen_status', 'pending')
                    ->whereNull('out_of_stock_at'))
                ->lockForUpdate()
                ->get();

            $toStrike = [];
            foreach ($launchedOrders as $order) {
                $pending = $order->items()
                    ->where('menu_item_id', $item->id)
                    ->where('kitchen_status', 'pending')
                    ->whereNull('out_of_stock_at')
                    ->lockForUpdate()
                    ->get();

                if ($pending->isNotEmpty()) {
                    $toStrike[] = [$order, $pending];
                }
            }

            // Mise à jour atomique : si deux déclarations arrivent en même temps, une seule passe
            $updated = MenuItem::whereKey($item->id)
                ->whereNull('out_of_stock_at')
                ->update([
                    'is_available' => false,
                    'out_of_stock_at' => now(),
                    'out_of_stock_reason' => $validated['reason'],
                    'out_of_stock_by' => $request->user()->id,
                ]);

            if ($updated === 0) {
                return null;
            }

            $changedOrders = [];
            $struckItems = [];
            foreach ($toStrike as [$order, $pending]) {
                foreach ($pending as $orderItem) {
                    $orderItem->update([
                        'out_of_stock_at' => now(),
                        'kitchen_status' => 'served',
                    ]);
                    $struckItems[] = [$order, $orderItem];
                }
                $order->recalculate();
                $changedOrders[] = $order;
            }

            return [$sentOrders, $changedOrders, $struckItems];
        });

        if ($result === null) {
            return response()->json(['message' => 'Ce plat est déjà en rupture.'], 422);
        }

        [$sentOrders, $changedOrders, $struckItems] = $result;

        // Diffusions après la transaction : si elle échoue, personne n'est prévenu à tort
        $item = $item->fresh();
        foreach ($sentOrders as $order) {
            $this->tryBroadcast(fn () => broadcast(new MenuItemOutOfStock($item, $order))->toOthers());
            // La cuisine voit le plat « Indisponible » et ne peut pas lancer la commande
            $this->tryBroadcast(fn () => broadcast(
                new KitchenOrderUpdated($order->fresh(['items', 'table']))
            )->toOthers());
        }

        foreach ($changedOrders as $order) {
            $this->tryBroadcast(fn () => broadcast(
                new KitchenOrderUpdated($order->fresh(['items', 'table']))
            )->toOthers());
        }

        foreach ($struckItems as [$order, $orderItem]) {
            $this->tryBroadcast(fn () => broadcast(
                new OutOfStockReported($order->fresh(['table']), $orderItem->fresh())
            )->toOthers());
        }

        LogService::log($request, 'menu.item_out_of_stock',
            "Article \"{$item->name}\" en rupture : {$validated['reason']}",
            'menu_item', $item->id);

        return response()->json($item->load('outOfStockBy:id,name'), 200);
    }

    public function markInStock(Request $request, MenuItem $item)
    {
        $this->ensureMenuItemBelongsToRestaurant($request, $item);
        $this->ensureCanRestock($request);

        if ($item->out_of_stock_at === null) {
            return response()->json(['message' => 'Ce plat n\'est pas en rupture.'], 422);
        }

        $item->update([
            'is_available' => true,
            'out_of_stock_at' => null,
            'out_of_stock_reason' => null,
            'out_of_stock_by' => null,
        ]);

               // La cuisine doit voir que le plat n'est plus « Indisponible » sur les commandes en attente
        $ordersToRefresh = Order::where('restaurant_id', $item->restaurant_id)
            ->where(function ($q) {
                $q->where(fn ($q) => $q->where('status', 'open')->whereNotNull('confirmed_at'))
                    ->orWhere('status', 'in_progress');
            })
            ->whereHas('items', fn ($q) => $q->where('menu_item_id', $item->id)
                ->where('kitchen_status', 'pending')
                ->whereNull('out_of_stock_at'))
            ->get();

        foreach ($ordersToRefresh as $order) {
            $this->tryBroadcast(fn () => broadcast(
                new KitchenOrderUpdated($order->fresh(['items', 'table']))
            )->toOthers());
        }

        LogService::log($request, 'menu.item_in_stock',
            "Article \"{$item->name}\" de nouveau disponible",
            'menu_item', $item->id);

        return response()->json($item->fresh(), 200);
    }

    private function tryBroadcast(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // Reverb indisponible
        }
    }
}
