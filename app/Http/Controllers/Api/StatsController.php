<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\Table;
use App\Models\ZReport;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StatsController extends Controller
{
    public function index(Request $request)
    {
        $restaurantId = $request->user()->restaurant_id;
        $tz = 'Africa/Porto-Novo';

        $stats = Cache::remember("stats_{$restaurantId}", 15, function () use ($restaurantId, $tz) {
            $localNow = Carbon::now($tz);
            $todayLocal = $localNow->toDateString();
            $fromUtc = $localNow->copy()->startOfDay()->utc();
            $toUtc = $localNow->copy()->endOfDay()->utc();

            $tables = Table::where('restaurant_id', $restaurantId)
                ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as occupied', ['occupied'])
                ->first();

            $activeOrders = Order::where('restaurant_id', $restaurantId)
                ->where(function ($q) {
                    $q->whereIn('status', Order::ACTIVE_STATUSES)
                        ->orWhere(fn ($q) => $q->where('status', 'open')->whereNotNull('confirmed_at'));
                })
                ->count();

            // todayOrders : nombre de commandes créées aujourd'hui (date métier = created_at)
            $todayOrders = Order::where('restaurant_id', $restaurantId)
                ->whereBetween('created_at', [$fromUtc, $toUtc])
                ->count();

            // todayRevenue : CA réalisé aujourd'hui (completed_at, cohérent avec Z et CashSummary)
            $todayRevenue = (int) Order::where('restaurant_id', $restaurantId)
                ->where('status', 'paid')
                ->whereBetween('completed_at', [$fromUtc, $toUtc])
                ->sum('total');

            return [
                'tables' => (int) $tables->total,
                'occupiedTables' => (int) $tables->occupied,
                'activeOrders' => $activeOrders,
                'todayOrders' => $todayOrders,
                'todayRevenue' => $todayRevenue,
            ];
        });

        return response()->json($stats);
    }

    public function zReport(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'cashier'], true),
            403,
            "Seuls le caissier, le gérant et l'administrateur peuvent consulter le rapport Z."
        );

        $restaurantId = $request->user()->restaurant_id;
        $tz = 'Africa/Porto-Novo';

        $referenceDate = $request->filled('date')
            ? Carbon::parse($request->input('date'), $tz)
            : Carbon::now($tz);

        return response()->json($this->reportData($restaurantId, $referenceDate));
    }

    /** Rapport Z en PDF : A4 ou ticket 80 mm, du jour en cours ou d'une clôture archivée. */
  public function zReportPdf(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'cashier'], true),
            403,
            "Seuls le caissier, le gérant et l'administrateur peuvent télécharger le rapport Z."
        );

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'format' => ['nullable', 'in:a4,ticket'],
            'report_id' => ['nullable', 'uuid'],
        ]);

        $restaurantId = $request->user()->restaurant_id;
        $tz = 'Africa/Porto-Novo';
        $referenceDate = ! empty($validated['date'])
            ? Carbon::parse($validated['date'], $tz)
            : Carbon::now($tz);
        $format = $validated['format'] ?? 'a4';

        if (! empty($validated['report_id'])) {
            $archived = ZReport::where('restaurant_id', $restaurantId)
                ->where('id', $validated['report_id'])
                ->with('closer:id,name')
                ->firstOrFail();

            $report = array_merge($archived->snapshot, [
                'closed' => true,
                'report_id' => $archived->id,
                'sequence_code' => $archived->code,
                'sequence_number' => $archived->sequence_number,
                'closed_at' => $archived->closed_at?->toIso8601String(),
                'closed_by' => $archived->closed_by,
                'closed_by_name' => $archived->closer?->name,
                'cash_counted' => $archived->cash_counted,
                'cash_difference' => $archived->cash_difference,
            ]);
        } else {
            $report = $this->reportData($restaurantId, $referenceDate);
        }

        $pdf = Pdf::loadView('reports.z-'.$format, [
            'report' => $report,
            'cashierName' => $report['closed_by_name'] ?? $request->user()->name,
        ]);

        if ($format === 'ticket') {
            $pdf->setPaper([0, 0, 226.77, 1100], 'portrait'); // 80 mm
        } else {
            $pdf->setPaper('A4', 'portrait');
        }

        $code = $report['closed'] ? $report['sequence_code'] : $report['next_sequence_code'];

        return $pdf->download("rapport-z-{$code}".($format === 'ticket' ? '-ticket' : '').'.pdf');
    }

   /** Rapport Z d'une date : figé s'il est clôturé à cette date, sinon calculé depuis la dernière clôture jusqu'à maintenant. */
    private function reportData(string $restaurantId, Carbon $referenceDate): array
    {
        $tz = 'Africa/Porto-Novo';
        $date = $referenceDate->copy()->timezone($tz);
        $dateString = $date->toDateString();

        $existing = ZReport::where('restaurant_id', $restaurantId)
            ->where('date', $dateString)
            ->with('closer:id,name')
            ->first();

        if ($existing) {
            return array_merge($existing->snapshot, [
                'closed' => true,
                'sequence_code' => $existing->code,
                'sequence_number' => $existing->sequence_number,
                'closed_at' => $existing->closed_at?->toIso8601String(),
                'closed_by' => $existing->closed_by,
                'closed_by_name' => $existing->closer?->name,
                'cash_counted' => $existing->cash_counted,
                'cash_difference' => $existing->cash_difference,
            ]);
        }

        $nowLocal = Carbon::now($tz);

        $lastClosed = ZReport::where('restaurant_id', $restaurantId)
            ->orderByDesc('closed_at')
            ->orderByDesc('created_at')
            ->first();

        $fromLocal = $lastClosed && $lastClosed->closed_at
            ? $lastClosed->closed_at->copy()->timezone($tz)
            : $date->copy()->startOfDay();

        $toLocal = $date->isSameDay($nowLocal)
            ? $nowLocal->copy()
            : $date->copy()->endOfDay();

        $nextSequence = (int) (ZReport::where('restaurant_id', $restaurantId)
            ->where('date', $dateString)
            ->max('sequence_number') ?? 0) + 1;

        return array_merge($this->computeReport($restaurantId, $fromLocal, $toLocal, $date), [
            'closed' => false,
            'period_from' => $fromLocal->toIso8601String(),
            'period_to' => $toLocal->toIso8601String(),
            'last_closed_at' => $lastClosed?->closed_at?->toIso8601String(),
            'last_closed_code' => $lastClosed?->code,
            'next_sequence_number' => $nextSequence,
            'next_sequence_code' => 'Z-'.$date->format('Ymd').'-'.str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT),
        ]);
    }

    /**
     * Calcul du rapport Z sur l'intervalle [fromLocal, toLocal] (en fuseau local).
     */
    private function computeReport(string $restaurantId, Carbon $fromLocal, Carbon $toLocal, ?Carbon $labelDate = null): array
    {
        $fromUtc = $fromLocal->copy()->utc();
        $toUtc = $toLocal->copy()->utc();
        $displayDate = ($labelDate ?? $toLocal)->toDateString();

        $paidOrders = Order::where('restaurant_id', $restaurantId)
            ->where('status', 'paid')
            ->whereBetween('completed_at', [$fromUtc, $toUtc])
            ->with([
                               'table:id,number,space',
                'user:id,name',
                'payments' => fn ($q) => $q->where('status', 'completed')->orderBy('created_at'),
            ])
            ->orderBy('completed_at')
            ->get(['id', 'order_number', 'table_id', 'user_id', 'total', 'subtotal', 'tax', 'service_charge', 'guest_count', 'created_at', 'completed_at']);

        $totalOrders = Order::where('restaurant_id', $restaurantId)
            ->whereBetween('created_at', [$fromUtc, $toUtc])
            ->count();

        $cancelledCount = Order::where('restaurant_id', $restaurantId)
            ->where('status', 'cancelled')
            ->whereBetween('created_at', [$fromUtc, $toUtc])
            ->count();

        $payments = Payment::whereHas(
            'order',
            fn ($q) => $q->where('restaurant_id', $restaurantId)
        )
            ->where('status', 'completed')
            ->whereBetween('created_at', [$fromUtc, $toUtc])
            ->get(['amount', 'method', 'operator']);

        $unclosedQuery = Order::where('restaurant_id', $restaurantId)
            ->where('status', 'served')
            ->where('due_amount', '>', 0);
        $unclosedCount = (clone $unclosedQuery)->count();
        $unclosedAmount = (int) $unclosedQuery->sum('due_amount');

        $breakdown = [
            'cash' => ['key' => 'cash', 'label' => 'Espèces', 'amount' => 0, 'count' => 0],
            'mtn_momo' => ['key' => 'mtn_momo', 'label' => 'MTN MoMo', 'amount' => 0, 'count' => 0],
            'moov_money' => ['key' => 'moov_money', 'label' => 'Moov Money', 'amount' => 0, 'count' => 0],
            'celtiis_cash' => ['key' => 'celtiis_cash', 'label' => 'Celtiis Cash', 'amount' => 0, 'count' => 0],
            'card' => ['key' => 'card', 'label' => 'Carte bancaire', 'amount' => 0, 'count' => 0],
        ];

        foreach ($payments as $payment) {
            if ($payment->method === 'cash') {
                $breakdown['cash']['amount'] += (int) $payment->amount;
                $breakdown['cash']['count']++;
            } elseif ($payment->method === 'card') {
                $breakdown['card']['amount'] += (int) $payment->amount;
                $breakdown['card']['count']++;
            } elseif ($payment->method === 'mobile_money' && isset($breakdown[$payment->operator])) {
                $breakdown[$payment->operator]['amount'] += (int) $payment->amount;
                $breakdown[$payment->operator]['count']++;
            }
        }

        $restaurant = Restaurant::find($restaurantId);

        // Tiroirs : sessions de caisse ouvertes sur la période
        $sessions = CashSession::whereHas('cashRegister', fn ($q) => $q->where('restaurant_id', $restaurantId))
            ->whereBetween('opened_at', [$fromUtc, $toUtc])
            ->get();

        $drawer = [
            'sessions_count' => $sessions->count(),
            'open_sessions_count' => $sessions->where('status', 'open')->count(),
            'opening_balance' => 0,
            'cash_sales' => 0,
            'movements_in' => 0,
            'movements_out' => 0,
            'expected_balance' => 0,
            'counted_balance' => null,
            'difference' => null,
        ];

        foreach ($sessions as $session) {
            $totals = $session->totals();
            $drawer['opening_balance'] += (int) $session->opening_balance;
            $drawer['cash_sales'] += $totals['cash_collected'];
            $drawer['movements_in'] += $totals['movements_in'];
            $drawer['movements_out'] += $totals['movements_out'];
            $drawer['expected_balance'] += $totals['expected_balance'];

            if ($session->status === 'closed') {
                $drawer['counted_balance'] = ($drawer['counted_balance'] ?? 0) + (int) $session->closing_balance;
                $drawer['difference'] = ($drawer['difference'] ?? 0) + (int) $session->difference;
            }
        }

        // Journal des tickets encaissés sur la période
        $tickets = $paidOrders->map(fn ($order) => [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'table_number' => $order->table?->number,
            'table_space' => $order->table?->space,
            'waiter_name' => $order->user?->name,
            'opened_at' => $order->created_at?->toIso8601String(),
            'paid_at' => $order->completed_at?->toIso8601String(),
            'total' => (int) $order->total,
            'payments' => $order->payments->map(fn ($p) => [
                'method' => $p->method,
                'operator' => $p->operator,
                'reference' => $p->reference,
                'amount' => (int) $p->amount,
            ])->values()->all(),
        ])->values()->all();

        return [
            'date' => $displayDate,
            'period_from' => $fromLocal->toIso8601String(),
            'period_to' => $toLocal->toIso8601String(),
            'restaurant' => [
                'name' => $restaurant?->name,
                'ifu' => $restaurant?->ifu,
                'rccm' => $restaurant?->rccm,
                'phone' => $restaurant?->phone,
                'address' => $restaurant?->address,
            ],
            'total_orders' => $totalOrders,
            'paid_orders' => $paidOrders->count(),
            'cancelled_orders' => $cancelledCount,
            'total_revenue' => (int) $paidOrders->sum('total'),
            'total_paid' => (int) $payments->sum('amount'),
            'payment_breakdown' => array_values($breakdown),
            'total_subtotal' => (int) $paidOrders->sum('subtotal'),
            'total_tax' => (int) $paidOrders->sum('tax'),
            'total_service_charge' => (int) $paidOrders->sum('service_charge'),
            'unclosed_orders' => $unclosedCount,
            'unclosed_amount' => $unclosedAmount,
            'guests_count' => (int) $paidOrders->sum('guest_count'),
            'cash_drawer' => $drawer,
            'tickets' => $tickets,
        ];
    }

    public function close(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'cashier'], true),
            403,
            "Seuls le caissier, le gérant et l'administrateur peuvent clôturer le rapport Z."
        );

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'cash_counted' => ['nullable', 'integer', 'min:0'],
        ]);

        $restaurantId = $request->user()->restaurant_id;
        $tz = 'Africa/Porto-Novo';
        $nowLocal = Carbon::now($tz);

        $reportDate = ! empty($validated['date'])
            ? Carbon::parse($validated['date'], $tz)
            : $nowLocal->copy();

        $dateString = $reportDate->toDateString();
        $dateCode = $reportDate->format('Ymd');

        $zReport = DB::transaction(function () use ($request, $restaurantId, $tz, $nowLocal, $reportDate, $dateString, $dateCode, $validated) {
            // Verrou : une seule clôture par restaurant et par date
            $existing = ZReport::where('restaurant_id', $restaurantId)
                ->where('date', $dateString)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw new HttpResponseException(
                    response()->json(['message' => 'Une clôture existe déjà pour cette date.'], 422)
                );
            }

            $lastClosed = ZReport::where('restaurant_id', $restaurantId)
                ->lockForUpdate()
                ->orderByDesc('closed_at')
                ->orderByDesc('created_at')
                ->first();

            $fromLocal = $lastClosed && $lastClosed->closed_at
                ? $lastClosed->closed_at->copy()->timezone($tz)
                : $reportDate->copy()->startOfDay();

            $toLocal = $reportDate->isSameDay($nowLocal)
                ? $nowLocal->copy()
                : $reportDate->copy()->endOfDay();

            $sequence = (ZReport::where('restaurant_id', $restaurantId)
                ->where('date', $dateString)
                ->lockForUpdate()
                ->max('sequence_number') ?? 0) + 1;

            $snapshot = $this->computeReport($restaurantId, $fromLocal, $toLocal, $reportDate);
            $code = "Z-{$dateCode}-".str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);

            $cashCounted = $validated['cash_counted'] ?? null;
            $cashDifference = null;

            if ($cashCounted !== null) {
                $drawer = $snapshot['cash_drawer'];
                $expectedCash = $drawer['sessions_count'] > 0
                    ? $drawer['expected_balance']
                    : (collect($snapshot['payment_breakdown'])->firstWhere('key', 'cash')['amount'] ?? 0);
                $cashDifference = $cashCounted - $expectedCash;
            }

            return ZReport::create([
                'id' => (string) Str::uuid(),
                'restaurant_id' => $restaurantId,
                'date' => $dateString,
                'sequence_number' => $sequence,
                'code' => $code,
                'snapshot' => $snapshot,
                'cash_counted' => $cashCounted,
                'cash_difference' => $cashDifference,
                'closed_by' => $request->user()->id,
                'closed_at' => $nowLocal->copy()->utc(),
            ]);
        });

        return response()->json([
            'id' => $zReport->id,
            'date' => $zReport->date instanceof Carbon ? $zReport->date->toDateString() : (string) $zReport->date,
            'sequence_number' => $zReport->sequence_number,
            'code' => $zReport->code,
            'snapshot' => $zReport->snapshot,
            'cash_counted' => $zReport->cash_counted,
            'cash_difference' => $zReport->cash_difference,
            'closed_by' => $zReport->closed_by,
            'closed_at' => $zReport->closed_at?->toIso8601String(),
        ], 201);
    }

    public function closedList(Request $request)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'cashier'], true),
            403,
            "Seuls le caissier, le gérant et l'administrateur peuvent consulter l'historique des clôtures."
        );

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ]);

        $perPage = min((int) ($validated['per_page'] ?? 30), 100);

        $query = ZReport::where('restaurant_id', $request->user()->restaurant_id)
            ->with(['closer:id,name,role'])
            ->orderByDesc('date')
            ->orderByDesc('sequence_number');

        if (! empty($validated['from'])) {
            $query->where('date', '>=', $validated['from']);
        }
        if (! empty($validated['to'])) {
            $query->where('date', '<=', $validated['to']);
        }

        $page = $query->paginate($perPage);

        $rows = $page->getCollection()->map(fn (ZReport $z) => [
            'id' => $z->id,
            'code' => $z->code,
            'date' => $z->date instanceof Carbon ? $z->date->toDateString() : (string) $z->date,
            'sequence_number' => $z->sequence_number,
            'total_revenue' => (int) ($z->snapshot['total_revenue'] ?? 0),
            'total_subtotal' => (int) ($z->snapshot['total_subtotal'] ?? 0),
            'total_tax' => (int) ($z->snapshot['total_tax'] ?? 0),
            'total_service_charge' => (int) ($z->snapshot['total_service_charge'] ?? 0),
            'paid_orders' => (int) ($z->snapshot['paid_orders'] ?? 0),
            'ifu' => $z->snapshot['restaurant']['ifu'] ?? null,
            'cash_counted' => $z->cash_counted,
            'cash_difference' => $z->cash_difference,
            'closed_at' => $z->closed_at?->toIso8601String(),
            'closed_by' => $z->closer ? [
                'id' => $z->closer->id,
                'name' => $z->closer->name,
                'role' => $z->closer->role,
            ] : null,
        ]);

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function closedShow(Request $request, string $id)
    {
        abort_unless(
            in_array($request->user()->role, ['admin', 'manager', 'cashier'], true),
            403,
            "Seuls le caissier, le gérant et l'administrateur peuvent consulter une clôture Z."
        );

        $z = ZReport::where('restaurant_id', $request->user()->restaurant_id)
            ->where('id', $id)
            ->with(['closer:id,name,role'])
            ->firstOrFail();

        return response()->json([
            'id' => $z->id,
            'code' => $z->code,
            'date' => $z->date instanceof Carbon ? $z->date->toDateString() : (string) $z->date,
            'sequence_number' => $z->sequence_number,
            'snapshot' => $z->snapshot,
            'cash_counted' => $z->cash_counted,
            'cash_difference' => $z->cash_difference,
            'closed_at' => $z->closed_at?->toIso8601String(),
            'closed_by' => $z->closer ? [
                'id' => $z->closer->id,
                'name' => $z->closer->name,
                'role' => $z->closer->role,
            ] : null,
        ]);
    }
}
