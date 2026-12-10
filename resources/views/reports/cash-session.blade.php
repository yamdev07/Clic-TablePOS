<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Rapport de caisse {{ $report['code'] ?? '' }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1a1a1a; }
        h1 { font-size: 17px; margin: 0 0 2px; }
        h2 { font-size: 13px; margin: 16px 0 4px; }
        h3 { font-size: 12px; margin: 16px 0 6px; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 5px 6px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
        th { background: #f3f3f3; font-size: 10px; }
        .right { text-align: right; }
        .total td { font-weight: bold; border-top: 2px solid #333; border-bottom: 0; }
        .box { border: 1px solid #ccc; padding: 8px; margin-top: 10px; }
        .ok { color: #047857; }
        .bad { color: #b91c1c; }
        .warn { color: #b45309; }
    </style>
</head>
<body>
@php
    $money = fn ($value) => number_format((int) $value, 0, ',', ' ').' F CFA';
    $when = fn ($iso) => $iso ? \Carbon\Carbon::parse($iso)->setTimezone('Africa/Porto-Novo')->format('d/m/Y à H:i') : '';
    $closed = ($report['status'] ?? '') === 'closed';
    $difference = $closed ? ($report['difference'] ?? null) : null;
    $register = $report['cash_register'] ?? null;
@endphp

<h1>{{ $restaurant->name }}</h1>
<div class="muted">
    {{ $restaurant->address }}@if ($restaurant->phone) · Tél : {{ $restaurant->phone }}@endif
</div>
@if ($restaurant->ifu || $restaurant->rccm)
    <div class="muted">
        @if ($restaurant->ifu)IFU : {{ $restaurant->ifu }}@endif
        @if ($restaurant->rccm) · RCCM : {{ $restaurant->rccm }}@endif
    </div>
@endif

<h2>Rapport de caisse · {{ $report['code'] ?? '' }}</h2>
<div class="muted">
    @if ($register)
        {{ $register['name'] ?? '' }}@if (! empty($register['code'])) ({{ $register['code'] }})@endif
        @if (! empty($register['location'])) · {{ $register['location'] }}@endif
    @endif
    · {{ $closed ? 'Session clôturée' : 'Session en cours' }}
</div>

<table style="margin-top: 10px;">
    <tr>
        <th>Ouverture</th>
        <th>Clôture</th>
    </tr>
    <tr>
        <td>{{ $report['opened_by']['name'] ?? '' }}<br><span class="muted">{{ $when($report['opened_at'] ?? null) }}</span></td>
        <td>
            @if ($closed)
                {{ $report['closed_by']['name'] ?? '' }}<br><span class="muted">{{ $when($report['closed_at'] ?? null) }}</span>
            @else
                <span class="muted">Session en cours</span>
            @endif
        </td>
    </tr>
</table>

<h3>Synthèse du tiroir-caisse</h3>
<table>
    <tr><td>Fond initial déclaré à l'ouverture</td><td class="right">{{ $money($report['opening_balance'] ?? 0) }}</td></tr>
    <tr><td>(+) Encaissements en espèces ({{ $report['payments_count'] ?? 0 }} ticket(s))</td><td class="right ok">+{{ $money($report['cash_collected'] ?? 0) }}</td></tr>
    <tr><td>(+) Apports en espèces</td><td class="right">+{{ $money($report['movements_in'] ?? 0) }}</td></tr>
    <tr><td>(-) Retraits en espèces</td><td class="right bad">-{{ $money($report['movements_out'] ?? 0) }}</td></tr>
    <tr class="total"><td>Solde théorique calculé</td><td class="right">{{ $money($report['expected_balance'] ?? 0) }}</td></tr>
</table>

@if ($closed)
    <div class="box">
        <strong>Comptage physique :</strong> {{ $money($report['closing_balance'] ?? 0) }}<br>
        <strong>Écart de caisse :</strong>
        @if ($difference === null)
            <span class="muted">non renseigné</span>
        @elseif ((int) $difference === 0)
            <span class="ok">0 F CFA (tiroir conforme)</span>
        @elseif ($difference > 0)
            <span class="warn">+{{ $money($difference) }} (excédent)</span>
        @else
            <span class="bad">{{ $money($difference) }} (manquant)</span>
        @endif
    </div>
@endif

<h3>Détail des mouvements ({{ count($report['movements'] ?? []) }})</h3>
<table>
    @forelse ($report['movements'] ?? [] as $movement)
        <tr>
            <td>{{ $movement['reason'] ?? '' }}<br><span class="muted">{{ $movement['by'] ?? '' }} · {{ $when($movement['at'] ?? null) }}</span></td>
            <td class="right {{ ($movement['type'] ?? '') === 'in' ? 'ok' : 'bad' }}">{{ ($movement['type'] ?? '') === 'in' ? '+' : '-' }}{{ $money($movement['amount'] ?? 0) }}</td>
        </tr>
    @empty
        <tr><td class="muted">Aucun mouvement manuel enregistré.</td></tr>
    @endforelse
</table>

<h3>Encaissements en espèces de la session ({{ count($report['cash_payments'] ?? []) }})</h3>
<table>
    @forelse ($report['cash_payments'] ?? [] as $payment)
        <tr>
            <td>
                #{{ $payment['order_number'] ?? '' }}
                · {{ isset($payment['table_number']) && $payment['table_number'] !== null ? 'Table '.$payment['table_number'].(! empty($payment['table_space']) ? ' · '.$payment['table_space'] : '') : 'À emporter' }}
                <br><span class="muted">{{ $payment['cashier'] ?? '' }} · {{ $when($payment['paid_at'] ?? null) }}</span>
            </td>
            <td class="right ok">+{{ $money($payment['amount'] ?? 0) }}</td>
        </tr>
    @empty
        <tr><td class="muted">Aucun règlement en espèces sur cette session.</td></tr>
    @endforelse
</table>

@if (! empty($report['opening_note']))
    <div class="box"><strong>Note d'ouverture :</strong> {{ $report['opening_note'] }}</div>
@endif
@if (! empty($report['closing_note']))
    <div class="box"><strong>Note de clôture :</strong> {{ $report['closing_note'] }}</div>
@endif

<p class="muted" style="margin-top: 24px;">Document généré le {{ now('Africa/Porto-Novo')->format('d/m/Y à H:i') }} · Clic&amp;Table POS</p>
</body>
</html>
