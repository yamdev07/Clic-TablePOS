<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Facture {{ $receipt['receipt_number'] ?? 'provisoire' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1a1a1a; }
        h1 { font-size: 18px; margin: 0; }
        .center { text-align: center; }
        .muted { color: #666; }
        .banner { margin: 12px 0; padding: 6px; text-align: center; font-weight: bold; border: 1px solid #999; }
        .banner.paid { border-color: #047857; color: #047857; }
        .banner.preview { border-color: #b45309; color: #b45309; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
        th { background: #f3f3f3; font-size: 10px; }
        .right { text-align: right; }
        .opt td { color: #666; font-size: 10px; border-bottom: 0; padding-top: 0; }
        .total td { font-weight: bold; font-size: 13px; border-top: 2px solid #333; border-bottom: 0; }
        h3 { font-size: 12px; margin: 16px 0 6px; }
    </style>
</head>
<body>
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', ' ').' F CFA';
    $when = fn ($iso) => $iso ? \Carbon\Carbon::parse($iso)->setTimezone('Africa/Porto-Novo')->format('d/m/Y à H:i') : '';
    $preview = (bool) ($receipt['preview'] ?? false);
    $restaurant = $receipt['restaurant'] ?? [];
    $order = $receipt['order'] ?? [];
    $totals = $receipt['totals'] ?? [];
    $methods = ['cash' => 'Espèces', 'card' => 'Carte bancaire', 'mobile_money' => 'Mobile Money'];
    $operators = ['mtn_momo' => 'MTN MoMo', 'moov_money' => 'Moov Money', 'celtiis_cash' => 'Celtiis Cash'];
@endphp

<div class="center">
    <h1>{{ $restaurant['name'] ?? '' }}</h1>
    <div class="muted">
        {{ $restaurant['address'] ?? '' }}@if (! empty($restaurant['phone'])) · Tél : {{ $restaurant['phone'] }}@endif
    </div>
    @if (! empty($restaurant['ifu']) || ! empty($restaurant['rccm']))
        <div class="muted">
            @if (! empty($restaurant['ifu']))IFU : {{ $restaurant['ifu'] }}@endif
            @if (! empty($restaurant['rccm'])) · RCCM : {{ $restaurant['rccm'] }}@endif
        </div>
    @endif
</div>

<div class="banner {{ $preview ? 'preview' : 'paid' }}">
    @if ($preview)
        APERÇU PROVISOIRE — commande non payée, numéro officiel attribué après encaissement
    @else
        FACTURE N° {{ $receipt['receipt_number'] ?? '' }}
    @endif
</div>

<table>
    <tr><td>Commande</td><td class="right">#{{ $order['order_number'] ?? '' }}</td></tr>
    <tr><td>Type</td><td class="right">{{ ($order['type'] ?? '') === 'takeaway' ? 'À emporter' : 'Sur place' }}</td></tr>
    <tr><td>Emplacement</td><td class="right">{{ ! empty($order['table']['number']) ? 'Table '.$order['table']['number'].(! empty($order['table']['space']) ? ' · '.$order['table']['space'] : '') : 'À emporter' }}</td></tr>
    @if (isset($order['guest_count']))
        <tr><td>Couverts</td><td class="right">{{ $order['guest_count'] }}</td></tr>
    @endif
    <tr><td>Date d'émission</td><td class="right">{{ $when($receipt['issued_at'] ?? null) }}</td></tr>
    <tr><td>Servi par</td><td class="right">{{ $order['waiter']['name'] ?? '' }}</td></tr>
</table>

<h3>Détail de la commande</h3>
<table>
    <tr><th>Qté · Désignation</th><th class="right">Total</th></tr>
    @forelse ($receipt['items'] ?? [] as $item)
        <tr>
            <td>{{ $item['quantity'] ?? 1 }}x {{ $item['name'] ?? '' }}</td>
            <td class="right">{{ $money($item['line_total'] ?? 0) }}</td>
        </tr>
        @foreach ($item['options'] ?? [] as $option)
            <tr class="opt">
                <td>↳ {{ $option['name'] ?? '' }}</td>
                <td class="right">{{ ($option['price_delta'] ?? 0) > 0 ? '+'.$money($option['price_delta']) : 'Inclus' }}</td>
            </tr>
        @endforeach
    @empty
        <tr><td class="muted" colspan="2">Aucun article.</td></tr>
    @endforelse
</table>

<table style="margin-top: 10px;">
    <tr><td>Sous-total HT</td><td class="right">{{ $money($totals['subtotal'] ?? 0) }}</td></tr>
    <tr><td>TVA @if (($totals['tax'] ?? 0) > 0)(18 %)@else(non appliquée)@endif</td><td class="right">{{ $money($totals['tax'] ?? 0) }}</td></tr>
    <tr><td>Frais de service @if (($totals['service_charge'] ?? 0) > 0)(5 %)@else(non appliqués)@endif</td><td class="right">{{ $money($totals['service_charge'] ?? 0) }}</td></tr>
    <tr class="total"><td>TOTAL TTC</td><td class="right">{{ $money($totals['total'] ?? 0) }}</td></tr>
    @unless ($preview)
        <tr><td>Montant réglé</td><td class="right">{{ $money($totals['paid_amount'] ?? 0) }}</td></tr>
    @endunless
</table>

<h3>Règlement</h3>
@forelse ($receipt['payments'] ?? [] as $payment)
    <div>
        {{ $methods[$payment['method'] ?? ''] ?? '' }}@if (! empty($payment['operator'])) ({{ $operators[$payment['operator']] ?? $payment['operator'] }})@endif
        — {{ $money($payment['amount'] ?? 0) }}
        @if (! empty($payment['reference'])) · Réf. {{ $payment['reference'] }}@endif
        <span class="muted"> · {{ $payment['cashier']['name'] ?? '' }} · {{ $when($payment['paid_at'] ?? null) }}</span>
    </div>
@empty
    <div class="muted">En attente du règlement en caisse.</div>
@endforelse

<p class="center muted" style="margin-top: 22px;">Merci de votre visite et à très bientôt !<br>Clic&amp;Table POS</p>
</body>
</html>
