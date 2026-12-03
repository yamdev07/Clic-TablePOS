@php
    $money = fn ($value) => number_format((int) $value, 0, ',', ' ').' F CFA';
    $closed = (bool) ($report['closed'] ?? false);
    $code = $closed ? ($report['sequence_code'] ?? '') : ($report['next_sequence_code'] ?? '');
    $number = $closed ? ($report['sequence_number'] ?? '') : ($report['next_sequence_number'] ?? '');
    $restaurant = $report['restaurant'] ?? [];
    $drawer = $report['cash_drawer'] ?? null;
    $hasDrawer = $drawer && (int) ($drawer['sessions_count'] ?? 0) > 0;
    $paid = (int) ($report['paid_orders'] ?? 0);
    $revenue = (int) ($report['total_revenue'] ?? 0);
    $dateLabel = \Carbon\Carbon::parse($report['date'] ?? now())->locale('fr')->translatedFormat('l j F Y');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Rapport Z {{ $code }}</title>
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
<div class="center">
    <div class="big">{{ $restaurant['name'] ?? '' }}</div>
    <div>{{ $restaurant['address'] ?? '' }}</div>
    @if (! empty($restaurant['phone']))<div>Tél : {{ $restaurant['phone'] }}</div>@endif
    @if (! empty($restaurant['ifu']))<div class="bold">N° IFU : {{ $restaurant['ifu'] }}</div>@endif
    @if (! empty($restaurant['rccm']))<div>RCCM : {{ $restaurant['rccm'] }}</div>@endif
    <div class="bold" style="margin-top: 4px;">*** RAPPORT FISCAL Z - CLÔTURE DE CAISSE ***</div>
    <div class="big">SÉQUENCE N° {{ $number }}</div>
    <div class="bold">{{ $code }}</div>
    <div>{{ $dateLabel }}</div>
    <div>Caissier(ère) : {{ $cashierName }}</div>
</div>
<div class="line"></div>
<table>
    <tr class="bold"><td>TOTAL BRUT TTC ENCAISSÉ :</td><td class="right">{{ $money($revenue) }}</td></tr>
    <tr><td>CHIFFRE D'AFFAIRES NET HT :</td><td class="right">{{ $money($report['total_subtotal'] ?? 0) }}</td></tr>
    <tr><td>TVA COLLECTÉE (18 %) :</td><td class="right">{{ $money($report['total_tax'] ?? 0) }}</td></tr>
    <tr><td>FRAIS DE SERVICE (5 %) :</td><td class="right">{{ $money($report['total_service_charge'] ?? 0) }}</td></tr>
    <tr><td>Nombre de tickets émis :</td><td class="right">{{ $paid }}</td></tr>
    <tr><td>Panier moyen / ticket :</td><td class="right">{{ $paid > 0 ? $money(round($revenue / $paid)) : '—' }}</td></tr>
</table>
<div class="line"></div>
<div class="bold">VENTILATION PAR OPÉRATEUR :</div>
<table>
    @foreach ($report['payment_breakdown'] ?? [] as $item)
        <tr><td>{{ $item['label'] ?? '' }} :</td><td class="right">{{ $money($item['amount'] ?? 0) }} ({{ (int) ($item['count'] ?? 0) }} tx)</td></tr>
    @endforeach
    <tr class="bold"><td>TOTAL TOUS RÈGLEMENTS :</td><td class="right">{{ $money($report['total_paid'] ?? 0) }}</td></tr>
</table>
<div class="line"></div>
<div class="bold">ÉTAT DU TIROIR-CAISSE :</div>
@if ($hasDrawer)
    <table>
        <tr><td>Fond d'ouverture :</td><td class="right">{{ $money($drawer['opening_balance'] ?? 0) }}</td></tr>
        <tr><td>Encaissements espèces :</td><td class="right">+{{ $money($drawer['cash_sales'] ?? 0) }}</td></tr>
        @if ((int) ($drawer['movements_in'] ?? 0) > 0)<tr><td>Apports :</td><td class="right">+{{ $money($drawer['movements_in']) }}</td></tr>@endif
        @if ((int) ($drawer['movements_out'] ?? 0) > 0)<tr><td>Retraits :</td><td class="right">-{{ $money($drawer['movements_out']) }}</td></tr>@endif
        <tr class="bold"><td>ESPÈCES EN CAISSE :</td><td class="right">{{ $money($drawer['expected_balance'] ?? 0) }}</td></tr>
        <tr>
            <td>ÉCART DE CAISSE :</td>
            <td class="right">
                @if (($drawer['difference'] ?? null) === null) en attente
                @elseif ((int) $drawer['difference'] === 0) 0 F CFA (CONFORME)
                @else {{ $money($drawer['difference']) }}
                @endif
            </td>
        </tr>
    </table>
@else
    <div>Aucune session de caisse ce jour-là.</div>
@endif
<div class="line"></div>
<div class="center">
    <div class="bold">{{ $closed ? 'CLÔTURE FISCALE Z N° '.$number.' VALIDÉE' : 'APERÇU — JOURNÉE NON CLÔTURÉE' }}</div>
    <div>SYSTÈME CERTIFIÉ CLIC&amp;TABLE POS</div>
    <div>DOCUMENT FISCAL À CONSERVER POUR LA COMPTABILITÉ</div>
</div>
</body>
</html>
