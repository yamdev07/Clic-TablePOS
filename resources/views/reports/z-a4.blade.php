@php
    $money = fn ($value) => number_format((int) $value, 0, ',', ' ').' F CFA';
    $when = fn ($iso) => $iso ? \Carbon\Carbon::parse($iso)->setTimezone('Africa/Porto-Novo')->format('d/m/Y à H:i') : '';
    $closed = (bool) ($report['closed'] ?? false);
    $code = $closed ? ($report['sequence_code'] ?? '') : ($report['next_sequence_code'] ?? '');
    $number = $closed ? ($report['sequence_number'] ?? '') : ($report['next_sequence_number'] ?? '');
    $restaurant = $report['restaurant'] ?? [];
    $drawer = $report['cash_drawer'] ?? null;
    $hasDrawer = $drawer && (int) ($drawer['sessions_count'] ?? 0) > 0;
    $paid = (int) ($report['paid_orders'] ?? 0);
    $revenue = (int) ($report['total_revenue'] ?? 0);
    $totalPaid = (int) ($report['total_paid'] ?? 0);
    $methods = ['cash' => 'Espèces', 'card' => 'Carte bancaire', 'mobile_money' => 'Mobile Money'];
    $operators = ['mtn_momo' => 'MTN MoMo', 'moov_money' => 'Moov Money', 'celtiis_cash' => 'Celtiis Cash'];
    $dateLabel = \Carbon\Carbon::parse($report['date'] ?? now())->locale('fr')->translatedFormat('l j F Y');
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Rapport Z {{ $code }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1a1a1a; }
        h1 { font-size: 17px; margin: 0; }
        h2 { font-size: 13px; margin: 0 0 2px; }
        h3 { font-size: 11.5px; margin: 16px 0 5px; }
        .muted { color: #666; }
        .banner { margin: 10px 0; padding: 7px 10px; border: 1px solid #b45309; color: #b45309; font-weight: bold; text-align: center; }
        .banner.closed { border-color: #047857; color: #047857; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 4px 6px; border-bottom: 1px solid #ddd; text-align: left; vertical-align: top; }
        th { background: #f3f3f3; font-size: 9px; }
        .right { text-align: right; }
        .big td { font-weight: bold; font-size: 12px; border-top: 2px solid #333; border-bottom: 0; }
        .ok { color: #047857; } .bad { color: #b91c1c; } .warn { color: #b45309; }
        .box { border: 1px solid #ccc; padding: 7px 9px; margin-top: 8px; }
    </style>
</head>
<body>
<h1>{{ $restaurant['name'] ?? '' }}</h1>
<div class="muted">{{ $restaurant['address'] ?? '' }}@if (! empty($restaurant['phone'])) · Tél : {{ $restaurant['phone'] }}@endif</div>
<div class="muted">
    @if (! empty($restaurant['ifu']))N° IFU : {{ $restaurant['ifu'] }}@endif
    @if (! empty($restaurant['rccm'])) · RCCM : {{ $restaurant['rccm'] }}@endif
</div>

<h2 style="margin-top: 14px;">Rapport Z · Clôture fiscale journalière</h2>
<div class="muted">Séquence N° {{ $number }} · {{ $code }} · {{ $dateLabel }} · Caissier(ère) : {{ $cashierName }}@if ($closed) · Clôturé le {{ $when($report['closed_at'] ?? null) }}@endif</div>

<div class="banner {{ $closed ? 'closed' : '' }}">
    {{ $closed ? 'RAPPORT CLÔTURÉ — période comptable figée' : 'APERÇU — journée non clôturée' }}
</div>

<h3>Totaux de la journée</h3>
<table>
    <tr><td>CA total encaissé (TTC)</td><td class="right">{{ $money($revenue) }} ({{ $paid }} ticket(s))</td></tr>
    <tr><td>Chiffre d'affaires net (HT)</td><td class="right">{{ $money($report['total_subtotal'] ?? 0) }}</td></tr>
    <tr><td>TVA collectée (18 %)</td><td class="right">{{ $money($report['total_tax'] ?? 0) }}</td></tr>
    <tr><td>Frais de service (5 %)</td><td class="right">{{ $money($report['total_service_charge'] ?? 0) }}</td></tr>
    <tr><td>Panier moyen</td><td class="right">{{ $paid > 0 ? $money(round($revenue / $paid)) : '—' }}</td></tr>
    <tr><td>Couverts servis</td><td class="right">{{ (int) ($report['guests_count'] ?? 0) }}</td></tr>
</table>

<h3>Règlements par canal</h3>
<table>
    <tr><th>Canal</th><th class="right">Transactions</th><th class="right">Montant</th><th class="right">Part</th></tr>
    @foreach ($report['payment_breakdown'] ?? [] as $item)
        <tr>
            <td>{{ $item['label'] ?? '' }}</td>
            <td class="right">{{ (int) ($item['count'] ?? 0) }}</td>
            <td class="right">{{ $money($item['amount'] ?? 0) }}</td>
            <td class="right">{{ $totalPaid > 0 ? number_format(($item['amount'] ?? 0) / $totalPaid * 100, 1, ',', ' ') : '0,0' }} %</td>
        </tr>
    @endforeach
    <tr class="big"><td>Total des règlements</td><td></td><td class="right">{{ $money($totalPaid) }}</td><td></td></tr>
</table>

<h3>Contrôle du tiroir-caisse</h3>
@if ($hasDrawer)
    <table>
        <tr><td>Fond d'ouverture de caisse</td><td class="right">{{ $money($drawer['opening_balance'] ?? 0) }}</td></tr>
        <tr><td>(+) Espèces encaissées</td><td class="right ok">+{{ $money($drawer['cash_sales'] ?? 0) }}</td></tr>
        <tr><td>(+) Apports de caisse</td><td class="right">+{{ $money($drawer['movements_in'] ?? 0) }}</td></tr>
        <tr><td>(-) Retraits de caisse</td><td class="right bad">-{{ $money($drawer['movements_out'] ?? 0) }}</td></tr>
        <tr class="big"><td>Solde théorique en tiroir</td><td class="right">{{ $money($drawer['expected_balance'] ?? 0) }}</td></tr>
    </table>
    <div class="box">
        @if (($drawer['counted_balance'] ?? null) === null)
            <span class="muted">Comptage physique : en attente de la clôture des sessions de caisse.</span>
        @else
            Comptage physique : <strong>{{ $money($drawer['counted_balance']) }}</strong> ·
            @if ((int) ($drawer['difference'] ?? 0) === 0)
                <span class="ok">écart 0 F CFA (conforme)</span>
            @elseif ($drawer['difference'] > 0)
                <span class="warn">écart +{{ $money($drawer['difference']) }} (excédent)</span>
            @else
                <span class="bad">écart {{ $money($drawer['difference']) }} (manquant)</span>
            @endif
        @endif
        @if ((int) ($drawer['open_sessions_count'] ?? 0) > 0)
            <div class="warn">{{ $drawer['open_sessions_count'] }} session(s) de caisse encore ouverte(s).</div>
        @endif
    </div>
@else
    <div class="muted">Aucune session de caisse ouverte ce jour-là.</div>
@endif

@if ((int) ($report['unclosed_orders'] ?? 0) > 0)
    <div class="box warn">{{ $report['unclosed_orders'] }} commande(s) servie(s) non soldée(s) : {{ $money($report['unclosed_amount'] ?? 0) }}</div>
@endif

<h3>Journal des tickets clôturés ({{ count($report['tickets'] ?? []) }})</h3>
<table>
    <tr><th>Ticket</th><th>Heure</th><th>Table</th><th>Serveur</th><th>Règlement</th><th>Réf.</th><th class="right">Montant TTC</th></tr>
    @forelse ($report['tickets'] ?? [] as $ticket)
        <tr>
            <td>#{{ $ticket['order_number'] ?? '' }}</td>
            <td>{{ $when($ticket['paid_at'] ?? null) }}</td>
            <td>{{ isset($ticket['table_number']) && $ticket['table_number'] !== null ? 'Table '.$ticket['table_number'].(! empty($ticket['table_space']) ? ' · '.$ticket['table_space'] : '') : 'À emporter' }}</td>
            <td>{{ $ticket['waiter_name'] ?? '' }}</td>
            <td>
                @foreach ($ticket['payments'] ?? [] as $payment)
                    {{ $methods[$payment['method'] ?? ''] ?? '' }}@if (! empty($payment['operator'])) ({{ $operators[$payment['operator']] ?? $payment['operator'] }})@endif<br>
                @endforeach
            </td>
            <td>
                @foreach ($ticket['payments'] ?? [] as $payment)
                    {{ $payment['reference'] ?? '' }}<br>
                @endforeach
            </td>
            <td class="right">{{ $money($ticket['total'] ?? 0) }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="muted">Aucun ticket clôturé.</td></tr>
    @endforelse
</table>

<p class="muted" style="margin-top: 20px;">Document généré le {{ now('Africa/Porto-Novo')->format('d/m/Y à H:i') }} · Clic&amp;Table POS · À conserver pour la comptabilité</p>
</body>
</html>
