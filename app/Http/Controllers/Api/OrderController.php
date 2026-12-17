<?php

namespace App\Http\Controllers\Api;

use App\Events\KitchenOrderUpdated;
use App\Events\NewOrderReceived;
use App\Events\OrderCancelled;
use App\Events\OrderStatusChanged;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\MenuItemOption;
use App\Models\Order;
use App\Models\OrderItemOption;
use App\Models\RestaurantSupplement;
use App\Models\Table;
use App\Services\LogService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    private const CANCEL_ROLES = ['admin', 'manager', 'waiter'];

    private const STATUS_ROLES = ['admin', 'manager', 'waiter'];

    private function ensureOrderBelongsToRestaurant(Request $request, Order $order): void
    {
        abort_unless(
            (string) $order->restaurant_id === (string) $request->user()->restaurant_id,
            404
        );
    }

    private function ensureOrderIsEditable(Order $order): void
    {
        // Modifiable tant que :
        // - la commande est "open" (brouillon OU envoyée mais pas encore lancée par le cuisinier)
        // - ET aucune demande d'encaissement en attente
        if ($order->status !== 'open' || $order->pending_collection_request_id !== null) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'Impossible de modifier cette commande : la préparation a commencé ou un encaissement est en attente.',
            ], 422));
        }
    }

    private function ensureOrderCanBeSent(Order $order): void
    {
        if ($order->status !== 'open' || $order->confirmed_at !== null) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'Cette commande ne peut plus être envoyée en cuisine.',
            ], 422));
        }
    }

    private const LIST_STATUSES = ['open', 'in_progress', 'ready', 'served', 'paid', 'cancelled'];

    public function index(Request $request)
    {
        // Filtre facultatif : ?status=served,ready
        $statuses = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) $request->query('status', '')))
        )));
        $unknown = array_diff($statuses, self::LIST_STATUSES);
        if ($unknown !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'status' => 'Statut inconnu : '.implode(', ', $unknown).'.',
            ]);
        }

              $orders = Order::with([
                        'table:id,number,space,capacity',
            'user:id,name,role',
            'items:id,order_id,menu_item_id,item_name,quantity,unit_price,total_price,kitchen_status,out_of_stock_at',
            'items.menuItem:id,preparation_time',
        ])
            ->where('restaurant_id', $request->user()->restaurant_id)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->orderBy('created_at', 'desc')
            ->paginate(30);

        // Durée estimée calculée par le backend ; la relation du plat ne sort pas dans le JSON
        $orders->getCollection()->transform(function (Order $order) {
            $order->setAttribute('estimated_prep_time', $order->estimatedPrepTime());
            $order->items->each->unsetRelation('menuItem');

            return $order;
        });

        return response()->json($orders);
    }

    public function show(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);

        return response()->json($order->load(['table', 'user:id,name', 'items.menuItem', 'payments']));
    }

    public function store(Request $request)
    {
        try {
            $request->validate([
                'type' => 'nullable|in:dine_in,takeaway',
                'table_id' => 'nullable|exists:tables,id',
                'guest_count' => 'nullable|integer|min:1|max:99',
            ]);

            $type = $request->input('type');
            $tableId = $request->input('table_id');

            if ($type === 'delivery') {
                return response()->json(['success' => false, 'message' => 'Les commandes de type delivery ne sont pas encore gérées.'], 422);
            }

            if ($type === 'takeaway' && $tableId !== null) {
                return response()->json(['success' => false, 'message' => 'Une commande à emporter ne peut pas avoir de table.'], 422);
            }

            if ($type === 'dine_in' && $tableId === null) {
                return response()->json(['success' => false, 'message' => 'Une commande sur place nécessite une table.'], 422);
            }

            if ($type === null) {
                $type = $tableId !== null ? 'dine_in' : 'takeaway';
            }

            $table = null;
            if ($tableId !== null) {
                $table = Table::findOrFail($tableId);
                if ((string) $table->restaurant_id !== (string) $request->user()->restaurant_id) {
                    return response()->json(['message' => 'Cette table appartient à un autre restaurant.'], 422);
                }
                if (! in_array($table->status, ['free', 'occupied'], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Table non disponible',
                        'status' => $table->status,
                    ], 422);
                }
            }

            $order = Order::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $request->user()->restaurant_id,
                'table_id' => $table?->id,
                'type' => $type,
                'user_id' => $request->user()->id,
                'status' => 'open',
                'guest_count' => $request->guest_count,
            ]);

            LogService::log($request, 'order.created',
                "Commande #{$order->order_number} créée".($table ? " — Table {$table->number}" : ' — À emporter'),
                'order', $order->id);
            $this->invalidateStatsCache($request);

            return response()->json(['success' => true, 'data' => $order->load('items')], 201);
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Erreur de validation', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return $this->internalError($e);
        }
    }

    public function addItem(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);
        $this->ensureOrderIsEditable($order);

        try {
            $request->validate([
                'menu_item_id' => 'required|exists:menu_items,id',
                'quantity' => 'integer|min:1',
                'special_instructions' => 'nullable|string|max:500',
                'options' => 'nullable|array',
                'options.*.menu_item_option_id' => 'required|uuid',
                'supplements' => 'nullable|array',
                'supplements.*.restaurant_supplement_id' => 'required|uuid',
            ]);

            $menuItem = MenuItem::findOrFail($request->menu_item_id);

            if ((string) $menuItem->restaurant_id !==
                (string) $request->user()->restaurant_id) {
                return response()->json([
                    'message' => 'Cet article appartient à un autre restaurant.',
                ], 404);
            }
                         if (! $menuItem->is_active) {
                return response()->json([
                    'message' => "Ce plat n'est plus au menu.",
                ], 422);
            }
            $quantity = $request->quantity ?? 1;
            $restaurantId = $request->user()->restaurant_id;

            $optionIds = collect($request->input('options', []))->pluck('menu_item_option_id')->all();
            $options = MenuItemOption::whereIn('id', $optionIds)->get()->keyBy('id');

            foreach ($optionIds as $id) {
                $opt = $options->get($id);
                if (! $opt || (string) $opt->menu_item_id !== (string) $menuItem->id) {
                    return response()->json(['message' => 'Option invalide pour ce plat.'], 422);
                }
            }

            $categorySlug = $menuItem->category?->slug;
            $requiresPiment = in_array($categorySlug, ['plats-principaux', 'grillades'], true);

            if ($requiresPiment) {
                $requiredCount = $options->where('type', 'required_single')->count();
                if ($requiredCount !== 1) {
                    return response()->json([
                        'message' => 'Vous devez choisir exactement une option obligatoire (ex : Pimenté / Non pimenté).',
                    ], 422);
                }

                $optionalSingleCount = $options->where('type', 'optional_single')->count();
                if ($optionalSingleCount > 1) {
                    return response()->json([
                        'message' => "Vous ne pouvez choisir qu'une seule option parmi les boissons.",
                    ], 422);
                }
            }

            $supplementIds = collect($request->input('supplements', []))
                ->pluck('restaurant_supplement_id')->all();

            if (! empty($supplementIds) && ! $requiresPiment) {
                return response()->json([
                    'message' => 'Les suppléments ne sont disponibles que pour les plats principaux et les grillades.',
                ], 422);
            }

            $supplements = RestaurantSupplement::whereIn('id', $supplementIds)
                ->where('restaurant_id', $restaurantId)
                ->get()->keyBy('id');

            if (count($supplements) !== count(array_unique($supplementIds))) {
                return response()->json(['message' => 'Un ou plusieurs suppléments sont introuvables.'], 422);
            }

            $basePrice = $menuItem->price;
            $optionsUnitDelta = 0;
            $frozenOptions = [];

            foreach ($options as $opt) {
                $priceDelta = 0;
                if ($opt->linked_menu_item_id) {
                    $linked = MenuItem::find($opt->linked_menu_item_id);
                    $priceDelta = $linked?->price ?? 0;
                } else {
                    $priceDelta = $opt->price_delta;
                }
                $optionsUnitDelta += $priceDelta;
                $frozenOptions[] = [
                    'source_type' => OrderItemOption::SOURCE_MENU_OPTION,
                    'source_id' => $opt->id,
                    'name' => $opt->name,
                    'price_delta' => $priceDelta,
                    'quantity' => 1,
                ];
            }

            foreach ($supplements as $supp) {
                $optionsUnitDelta += $supp->price_delta;
                $frozenOptions[] = [
                    'source_type' => OrderItemOption::SOURCE_SUPPLEMENT,
                    'source_id' => $supp->id,
                    'name' => $supp->name,
                    'price_delta' => $supp->price_delta,
                    'quantity' => 1,
                ];
            }

            $unitPrice = $basePrice;
            $totalPrice = ($basePrice + $optionsUnitDelta) * $quantity;
            $optionsTotal = $optionsUnitDelta * $quantity;

            $orderItem = $order->items()->create([
                'id' => (string) Str::uuid(),
                'menu_item_id' => $menuItem->id,
                'item_name' => $menuItem->name,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'options_total' => $optionsTotal,
                'kitchen_status' => 'pending',
                'special_instructions' => $request->special_instructions,
            ]);

            foreach ($frozenOptions as $frozen) {
                $orderItem->options()->create($frozen);
            }

            $order->recalculate();
            // Si la commande est envoyée en cuisine, notifier la cuisine du changement
            if ($order->confirmed_at !== null) {
                $this->tryBroadcast(fn () => broadcast(
                    new KitchenOrderUpdated($order->fresh(['items', 'table']))
                )->toOthers());
            }

            LogService::log($request, 'order.item_added',
                "Ajout x{$quantity} {$menuItem->name} → commande #{$order->order_number}",
                'order', $order->id);

            return response()->json(['success' => true, 'data' => $orderItem->load('options')], 201);

        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Erreur de validation', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            return $this->internalError($e);
        }
    }

    public function removeItem(Request $request, Order $order, $itemId)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);
        $this->ensureOrderIsEditable($order);
        try {
            $item = $order->items()->where('id', $itemId)->first();
            $itemName = $item?->item_name ?? 'article';

            $order->items()->where('id', $itemId)->delete();
            $order->recalculate();
            // Si la commande est envoyée en cuisine, notifier la cuisine
            if ($order->confirmed_at !== null) {
                $this->tryBroadcast(fn () => broadcast(
                    new KitchenOrderUpdated($order->fresh(['items', 'table']))
                )->toOthers());
            }

            LogService::log($request, 'order.item_removed',
                "Suppression de \"{$itemName}\" — commande #{$order->order_number}",
                'order', $order->id);

            return response()->json(['success' => true, 'message' => 'Item supprimé']);

        } catch (\Exception $e) {
            return $this->internalError($e);
        }
    }

    public function confirm(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);
        $this->ensureOrderCanBeSent($order);
        try {
            $order->update(['confirmed_at' => now()]);

            LogService::log($request, 'order.confirmed',
                "Commande #{$order->order_number} confirmée",
                'order', $order->id);

            return response()->json(['success' => true, 'message' => 'Commande confirmée']);

        } catch (\Exception $e) {
            return $this->internalError($e);
        }
    }

    public function cancel(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);

        return $this->cancelOrder($request, $order);
    }

    /**
     * Envoi en cuisine : la commande reste « Ouverte » (visible par le cuisinier)
     * et passe « En préparation » quand il lance le premier plat.
     */
    public function sendToKitchen(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);
        $this->ensureOrderCanBeSent($order);
        try {
            $order->update(['confirmed_at' => now()]);
            $order->table?->syncCurrentOrder();

            $this->tryBroadcast(fn () => broadcast(new NewOrderReceived($order))->toOthers());

            LogService::log($request, 'order.sent_to_kitchen',
                "Commande #{$order->order_number} envoyée en cuisine",
                'order', $order->id);
            $this->invalidateStatsCache($request);

            return response()->json(['success' => true, 'message' => 'Commande envoyée en cuisine']);

        } catch (\Exception $e) {
            return $this->internalError($e);
        }
    }

    public function updateStatus(Request $request, Order $order)
    {
        $this->ensureOrderBelongsToRestaurant($request, $order);
        abort_unless(
            in_array($request->user()->role, self::STATUS_ROLES, true),
            403,
            "Le cuisinier ne peut pas modifier directement le statut global d'une commande."
        );
        if ($request->input('status') === 'cancelled') {
            return $this->cancelOrder($request, $order);
        }
        if (in_array($order->status, ['paid', 'cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Cette commande est terminée : son statut ne peut plus changer.',
            ], 422);
        }
        if ($request->input('status') === 'paid') {
            return response()->json([
                'success' => false,
                'message' => 'Une commande passe en payée uniquement par un paiement.',
            ], 422);
        }
        if ($request->input('status') === 'in_progress' && $order->status === 'open') {
            return $this->sendToKitchen($request, $order);
        }

        try {
            $request->validate([
                'status' => 'required|in:open,in_progress,ready,served,paid,cancelled',
            ]);
            $allowedTransitions = [
                'ready' => 'served',
            ];

            if ($order->status === 'in_progress' && $request->status === 'ready') {
                return response()->json([
                    'success' => false,
                    'message' => 'Une commande est marquée prête depuis la cuisine, pas par cette route.',
                ], 422);
            }

            if (($allowedTransitions[$order->status] ?? null) !== $request->status) {
                $message = $request->status === 'open'
                    ? 'Une commande envoyée en cuisine ne peut pas redevenir ouverte.'
                    : 'Transition de statut invalide. Respectez l’ordre : open → in_progress → ready → served.';

                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 422);
            }
            $oldStatus = $order->status;

            DB::transaction(function () use ($order, $request) {
                $order->update(['status' => $request->status]);

                if ($request->status === 'served') {
                    $order->items()->update(['kitchen_status' => 'served']);
                }
            });

            if (in_array($request->status, ['paid', 'cancelled']) && $order->table) {
                $order->table->update(['status' => 'free', 'current_order_id' => null]);
            }

            $order->refresh();

            if ($request->status === 'served') {
                $this->tryBroadcast(
                    fn () => broadcast(new KitchenOrderUpdated($order->fresh(['items', 'table'])))->toOthers()
                );
            }

            $this->tryBroadcast(
                fn () => broadcast(new OrderStatusChanged($order, $oldStatus))->toOthers()
            );

            LogService::log($request, 'order.status_updated',
                "Commande #{$order->order_number} : {$oldStatus} → {$request->status}",
                'order', $order->id,
                ['status' => $oldStatus], ['status' => $request->status]);
            $this->invalidateStatsCache($request);

            return response()->json(['success' => true, 'data' => $order]);

        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => 'Erreur de validation', 'errors' => $e->errors()], 422);
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Une erreur interne est survenue.',
            ], 500);
        }
    }

    private function ensureCanCancel(Request $request): void
    {
        if (! in_array($request->user()->role, self::CANCEL_ROLES, true)) {
            abort(403, "Seuls le serveur, le gérant et l'administrateur peuvent annuler une commande.");
        }
    }

    private function cancelOrder(Request $request, Order $order)
    {
        $this->ensureCanCancel($request);

        $oldStatus = null;

        $error = DB::transaction(function () use ($order, &$oldStatus) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            $oldStatus = $locked->status;

            if (in_array($locked->status, ['paid', 'cancelled'], true)) {
                return 'Cette commande ne peut plus être annulée.';
            }

            $items = $locked->items()
                ->lockForUpdate()
                ->get(['id', 'kitchen_status', 'out_of_stock_at']);

            $started = $items->contains(fn ($item) => $item->out_of_stock_at === null
                && $item->kitchen_status !== 'pending'
            );

            if ($started || in_array($locked->status, ['ready', 'served'], true)) {
                return "Impossible d'annuler cette commande : la préparation d'au moins un plat a déjà commencé.";
            }

            $locked->update(['status' => 'cancelled']);
            $locked->table?->syncCurrentOrder();

            return null;
        });

        if ($error) {
            return response()->json(['success' => false, 'message' => $error], 422);
        }

        $order->refresh();

        $this->tryBroadcast(fn () => broadcast(new OrderStatusChanged($order, $oldStatus))->toOthers());
        $this->tryBroadcast(fn () => broadcast(new OrderCancelled($order)));

        LogService::log($request, 'order.cancelled',
            "Commande #{$order->order_number} annulée",
            'order', $order->id,
            ['status' => $oldStatus], ['status' => 'cancelled']);
        $this->invalidateStatsCache($request);

        return response()->json(['success' => true, 'message' => 'Commande annulée', 'data' => $order]);
    }

    private function internalError(\Throwable $e)
    {
        report($e);

        return response()->json([
            'success' => false,
            'message' => 'Une erreur interne est survenue.',
        ], 500);
    }

    private function tryBroadcast(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            // Reverb indisponible
        }
    }

    private function invalidateStatsCache(Request $request): void
    {
        Cache::forget("stats_{$request->user()->restaurant_id}");
    }
}
