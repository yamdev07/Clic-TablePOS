<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Ticket {{ $receipt['receipt_number'] ?? 'provisoire' }}</title>
    <style>
        @page { margin: 6px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #000; }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .line { border-top: 1px dashed #000; margin: 5px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 1px 0; vertical-align: top; }
        .big { font-size: 10px; font-weight: bold; }
    </style>
</head>
<body>
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', ' ').' F CFA';
    $when = fn ($iso) => $iso ? \Carbon\Carbon::parse($iso)->setTimezone('Africa/Porto-Novo')->format('d/m/Y H:i') : '';
    $preview = (bool) ($receipt['preview'] ?? false);
    $restaurant = $receipt['restaurant'] ?? [];
    $order = $receipt['order'] ?? [];
    $totals = $receipt['totals'] ?? [];
    $methods = ['cash' => 'Espèces', 'card' => 'Carte bancaire', 'mobile_money' => 'Mobile Money'];
    $operators = ['mtn_momo' => 'MTN MoMo', 'moov_money' => 'Moov Money', 'celtiis_cash' => 'Celtiis Cash'];
@endphp

<div class="center">
    <div class="big">{{ $restaurant['name'] ?? '' }}</div>
    <div>{{ $restaurant['address'] ?? '' }}</div>
    @if (! empty($restaurant['phone']))<div>Tél : {{ $restaurant['phone'] }}</div>@endif
    @if (! empty($restaurant['ifu']))<div>IFU : {{ $restaurant['ifu'] }}</div>@endif
    @if (! empty($restaurant['rccm']))<div>RCCM : {{ $restaurant['rccm'] }}</div>@endif
</div>
<div class="line"></div>
<div class="center bold">
    @if ($preview) APERÇU PROVISOIRE @else FACTURE N° {{ $receipt['receipt_number'] ?? '' }} @endif
</div>
<div>Commande #{{ $order['order_number'] ?? '' }} · {{ ! empty($order['table']['number']) ? 'Table '.$order['table']['number'].(! empty($order['table']['space']) ? ' · '.$order['table']['space'] : '') : 'À emporter' }}</div>
<div>{{ $when($receipt['issued_at'] ?? null) }} · {{ $order['waiter']['name'] ?? '' }}</div>
<div class="line"></div>

<table>
    @foreach ($receipt['items'] ?? [] as $item)
        <tr><td>{{ $item['quantity'] ?? 1 }}x {{ $item['name'] ?? '' }}</td><td class="right">{{ $money($item['line_total'] ?? 0) }}</td></tr>
        @foreach ($item['options'] ?? [] as $option)
            <tr><td>&nbsp;&nbsp;↳ {{ $option['name'] ?? '' }}</td><td class="right">{{ ($option['price_delta'] ?? 0) > 0 ? '+'.$money($option['price_delta']) : '' }}</td></tr>
        @endforeach
    @endforeach
</table>
<div class="line"></div>
<table>
    <tr><td>Sous-total HT</td><td class="right">{{ $money($totals['subtotal'] ?? 0) }}</td></tr>
    <tr><td>TVA</td><td class="right">{{ $money($totals['tax'] ?? 0) }}</td></tr>
    <tr><td>Frais de service</td><td class="right">{{ $money($totals['service_charge'] ?? 0) }}</td></tr>
    <tr class="big"><td>TOTAL TTC</td><td class="right">{{ $money($totals['total'] ?? 0) }}</td></tr>
</table>
<div class="line"></div>
@forelse ($receipt['payments'] ?? [] as $payment)
    <div>{{ $methods[$payment['method'] ?? ''] ?? '' }}@if (! empty($payment['operator'])) ({{ $operators[$payment['operator']] ?? $payment['operator'] }})@endif : {{ $money($payment['amount'] ?? 0) }}</div>
    @if (! empty($payment['reference']))<div>Réf. {{ $payment['reference'] }}</div>@endif
    <div>Encaissé par {{ $payment['cashier']['name'] ?? '' }}</div>
@empty
    <div class="center bold">EN ATTENTE DU RÈGLEMENT EN CAISSE</div>
@endforelse
<div class="line"></div>
<div class="center">Merci de votre visite !</div>
</body>
</html>
