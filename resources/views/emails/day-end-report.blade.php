@php
    $shop = config('services.shop_name') ?: config('app.name');
    $s = $reportData['summary'];
    $t = $s['today'];
    $c = $s['comparison'];
    $v = $s['verdict'];

    $rs = fn ($n) => 'Rs ' . number_format((float) $n, 2);
    $num = fn ($n, $d = 2) => number_format((float) $n, $d);
    // "▲ 12.5% vs avg" chip, green up / amber down
    $delta = function ($pct, $label = 'vs 7-day avg') {
        if ($pct === null) return '';
        $up = $pct >= 0;
        $color = $up ? '#0a6b28' : '#b26a00';
        return '<div style="font-size:12px;color:' . $color . ';margin-top:4px;">' . ($up ? '▲' : '▼') . ' ' . number_format(abs($pct), 1) . '% ' . e($label) . '</div>';
    };

    $card = 'background:#ffffff;border:1px solid #e3e8e5;border-radius:10px;';
    $h2 = 'margin:28px 0 10px;font-size:18px;color:#0a3d1c;border-bottom:2px solid #0a6b28;padding-bottom:6px;';
    $th = 'background:#0a6b28;color:#ffffff;padding:8px 6px;font-size:12px;font-weight:600;text-align:left;';
    $thr = $th . 'text-align:right;';
    $td = 'padding:7px 6px;font-size:13px;border-bottom:1px solid #eef1ef;color:#2b2b2b;';
    $tdr = $td . 'text-align:right;';
    $tot = 'padding:8px 6px;font-size:13px;font-weight:700;background:#eef6f0;color:#0a3d1c;';
    $totr = $tot . 'text-align:right;';
    $tbl = 'width:100%;border-collapse:collapse;';

    $trendMax = max(array_merge([$t['sales']], array_column($c['trend'], 'sales'))) ?: 1;
@endphp
<!DOCTYPE html>
<html lang="si">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{ $shop }} - Day End Report {{ $reportData['processLogDate'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f2f5f3;font-family:'Segoe UI',Roboto,Helvetica,Arial,'Noto Sans Sinhala','Iskoola Pota',sans-serif;color:#2b2b2b;">
<table role="presentation" style="width:100%;border-collapse:collapse;background:#f2f5f3;">
<tr><td align="center" style="padding:20px 10px;">
<table role="presentation" style="width:100%;max-width:760px;border-collapse:collapse;">

{{-- ================= HEADER ================= --}}
<tr><td style="background:#0a6b28;background:linear-gradient(135deg,#0a6b28,#13874a);border-radius:12px 12px 0 0;padding:26px 28px;color:#ffffff;">
    <div style="font-size:13px;letter-spacing:1px;text-transform:uppercase;opacity:.85;">{{ $shop }}</div>
    <div style="font-size:26px;font-weight:700;margin-top:4px;">Day End Report · දෛනික වාර්තාව</div>
    <div style="font-size:15px;margin-top:6px;opacity:.9;">{{ \Carbon\Carbon::parse($reportData['processLogDate'])->format('l, d F Y') }}</div>
</td></tr>

<tr><td style="background:#ffffff;padding:24px 28px 30px;border-radius:0 0 12px 12px;">

{{-- ================= VERDICT ================= --}}
<table role="presentation" style="{{ $tbl }}background:{{ $v['bg'] }};border-left:6px solid {{ $v['color'] }};border-radius:10px;">
<tr>
    <td style="padding:18px 8px 18px 20px;width:64px;font-size:44px;vertical-align:middle;">{{ $v['emoji'] }}</td>
    <td style="padding:18px 20px 18px 6px;vertical-align:middle;">
        <div style="font-size:24px;font-weight:700;color:{{ $v['color'] }};">{{ $v['title'] }}</div>
        <div style="font-size:15px;font-weight:600;color:{{ $v['color'] }};margin-top:2px;">{{ $v['titleSi'] }}</div>
        <div style="font-size:14px;color:#3d3d3d;margin-top:8px;line-height:1.5;">{{ $v['message'] }}</div>
    </td>
</tr>
</table>

{{-- ================= KPI TILES ================= --}}
@php
    $tiles = [
        ['💵', 'Total Sales', 'මුළු විකුණුම්', $rs($t['sales']), $delta($c['sales_vs_avg'])],
        ['💰', 'Commission Earned', 'කොමිස් ආදායම', $rs($t['commission']), $delta($c['commission_vs_avg'])],
        ['⚖️', 'Weight Handled', 'මුළු බර', $num($t['weight']) . ' kg', $delta($c['weight_vs_avg'])],
        ['🧾', 'Bills', 'බිල්පත්', $num($t['bills'], 0), $c['previous'] ? '<div style="font-size:12px;color:#6b6b6b;margin-top:4px;">prev. day: ' . $c['previous']['bills'] . '</div>' : ''],
        ['🤝', 'Customers', 'පාරිභෝගිකයින්', $num($t['customers'], 0), '<div style="font-size:12px;color:#6b6b6b;margin-top:4px;">' . $t['suppliers'] . ' suppliers</div>'],
        ['📊', 'Average Bill', 'සාමාන්‍ය බිල', $rs($t['average_bill']), '<div style="font-size:12px;color:#6b6b6b;margin-top:4px;">' . $num($t['packs'], 0) . ' packs</div>'],
    ];
@endphp
<table role="presentation" style="{{ $tbl }}margin-top:18px;">
@foreach (array_chunk($tiles, 3) as $row)
<tr>
@foreach ($row as $tile)
    <td style="width:33.33%;padding:6px;vertical-align:top;">
        <div style="{{ $card }}padding:14px 14px 12px;">
            <div style="font-size:12px;color:#6b6b6b;">{{ $tile[0] }} {{ $tile[1] }}</div>
            <div style="font-size:11px;color:#9a9a9a;">{{ $tile[2] }}</div>
            <div style="font-size:20px;font-weight:700;color:#0a3d1c;margin-top:6px;">{{ $tile[3] }}</div>
            {!! $tile[4] !!}
        </div>
    </td>
@endforeach
</tr>
@endforeach
</table>

{{-- ================= HIGHLIGHTS ================= --}}
<h2 style="{{ $h2 }}">✨ Today's Highlights · අද දවසේ විශේෂාංග</h2>
<table role="presentation" style="{{ $tbl }}">
@foreach ($s['highlights'] as $line)
<tr><td style="padding:7px 4px;font-size:14px;line-height:1.5;border-bottom:1px dashed #e3e8e5;">{{ $line }}</td></tr>
@endforeach
</table>

{{-- ================= DAY END CASH REPORT ================= --}}
@php $cr = $reportData['cash_report'] ?? null; @endphp
@if ($cr)
<h2 style="{{ $h2 }}">💵 Day End Cash Report · විකුණුම් වාර්තාව</h2>
<table style="{{ $tbl }}border:1px solid #d5dfd8;">
<tr><td style="{{ $td }}background:#f5f8f6;">මුළු වෙළදාමේ එකතුව · Total sales</td><td style="{{ $tdr }}background:#f5f8f6;font-size:16px;font-weight:700;" colspan="3">{{ $num($cr['sales_total']) }}</td></tr>
<tr>
<td style="{{ $td }}">ලොරි වලින් ලද ආදායම · From lorries</td><td style="{{ $tdr }}">{{ $num(0) }}</td>
<td style="{{ $td }}">ගොවියන්ගෙන් ලද ආදායම · From farmers</td><td style="{{ $tdr }}font-weight:600;">{{ $num($cr['commission']) }}<div style="font-size:11px;color:#777;font-weight:400;">paid: {{ $num($cr['supplier_total']) }}</div></td>
</tr>
</table>
<table style="{{ $tbl }}margin-top:10px;">
<tr><th style="{{ $th }}">විස්තරය</th><th style="{{ $thr }}">ලැබීම</th><th style="{{ $thr }}">ගෙවීම</th></tr>
<tr><td style="{{ $td }}">මුළු වෙළදාමේ එකතුව</td><td style="{{ $tdr }}">{{ $num($cr['sales_total']) }}</td><td style="{{ $tdr }}"></td></tr>
<tr><td style="{{ $td }}">කොමිස් අඩු කර ලොරි වලට ගෙවූ මුදල</td><td style="{{ $tdr }}"></td><td style="{{ $tdr }}">{{ $num(0) }}</td></tr>
<tr><td style="{{ $td }}">කොමිස් අඩු කර ගොවියන්ට ගෙවූ මුදල</td><td style="{{ $tdr }}"></td><td style="{{ $tdr }}">{{ $num($cr['supplier_total']) }}</td></tr>
<tr><td style="{{ $td }}">බෙදා හරිනු ලැබූ මුළු කුලී එකතුව</td><td style="{{ $tdr }}"></td><td style="{{ $tdr }}">{{ $num($cr['kuliya_total']) }}</td></tr>
<tr><td style="{{ $td }}">දවස ආරම්භයේ ලාච්චුවේ තිබූ මුදල</td><td style="{{ $tdr }}">{{ $num($cr['opening_cash']) }}@unless($cr['opening_cash_entered'])<div style="font-size:11px;color:#b26a00;">not entered</div>@endunless</td><td style="{{ $tdr }}"></td></tr>
<tr><td style="{{ $td }}">වෙනත් ලැබීම්/ආදායම</td><td style="{{ $tdr }}">{{ $num(0) }}</td><td style="{{ $tdr }}"></td></tr>
@forelse ($cr['loan_rows'] as $lr)
<tr><td style="{{ $td }}color:#444;">{{ $lr['description'] }}</td><td style="{{ $tdr }}">{{ $lr['received'] !== null ? $num($lr['received']) : '' }}</td><td style="{{ $tdr }}">{{ $lr['paid'] !== null ? $num($lr['paid']) : '' }}</td></tr>
@empty
<tr><td style="{{ $td }}text-align:center;color:#777;" colspan="3">ණය වාර්තා නැත · No loan entries</td></tr>
@endforelse
<tr><td style="{{ $tot }}">එකතුවන් · Totals</td><td style="{{ $totr }}">{{ $num($cr['total_received']) }}</td><td style="{{ $totr }}">{{ $num($cr['total_paid']) }}</td></tr>
</table>
<table role="presentation" style="{{ $tbl }}margin-top:10px;">
<tr>
<td style="width:33.33%;padding:6px 6px 6px 0;vertical-align:top;"><div style="{{ $card }}padding:12px;background:#0a6b28;border-color:#0a6b28;"><div style="font-size:12px;color:#d7eedd;">ඇතැති මුදල · Cash in hand</div><div style="font-size:19px;font-weight:700;color:#fff;margin-top:4px;">{{ $rs($cr['cash_in_hand']) }}</div></div></td>
<td style="width:33.33%;padding:6px;vertical-align:top;"><div style="{{ $card }}padding:12px;"><div style="font-size:12px;color:#6b6b6b;">කුලී මුදල අඩු නොකර ඇතැති මුදල</div><div style="font-size:19px;font-weight:700;color:#0a3d1c;margin-top:4px;">{{ $rs($cr['cash_in_hand_less_kuliya']) }}</div></div></td>
<td style="width:33.33%;padding:6px 0 6px 6px;vertical-align:top;"><div style="{{ $card }}padding:12px;"><div style="font-size:12px;color:#6b6b6b;">මුළු කොමිස් ආදායම · Commission</div><div style="font-size:19px;font-weight:700;color:#0a3d1c;margin-top:4px;">{{ $rs($cr['commission']) }}</div></div></td>
</tr>
</table>
<table style="{{ $tbl }}margin-top:6px;">
<tr><td style="{{ $td }}">මුළු හානිය · Damages</td><td style="{{ $tdr }}color:#c40000;">{{ $num($cr['total_damages']) }}</td><td style="{{ $td }}">මුළු විකිණුම් ප්‍රමාණය · Qty sold</td><td style="{{ $tdr }}">{{ $num($cr['total_qty_sold']) }} kg</td></tr>
<tr><td style="{{ $td }}">අද දින පරණ නය · Old loans</td><td style="{{ $tdr }}">{{ $num($cr['total_old_loans']) }}</td><td style="{{ $td }}">අද දින නය ගැනීම · Loans today</td><td style="{{ $tdr }}">{{ $num($cr['total_today_loans']) }}</td></tr>
<tr><td style="{{ $td }}">පළමු බිල · First bill</td><td style="{{ $tdr }}">{{ $cr['first_bill_time'] }} <span style="color:#777;">(#{{ $cr['first_bill_no'] }})</span></td><td style="{{ $td }}">අවසන් බිල · Last bill</td><td style="{{ $tdr }}">{{ $cr['last_bill_time'] }} <span style="color:#777;">(#{{ $cr['last_bill_no'] }})</span></td></tr>
<tr><td style="{{ $td }}">මුළු මුද්‍රිත බිල්පත් · Bills printed</td><td style="{{ $tdr }}">{{ $cr['total_bills_printed'] }}</td><td style="{{ $td }}"></td><td style="{{ $tdr }}"></td></tr>
</table>
@endif

{{-- ================= SALES ADJUSTMENTS (DETAILED) ================= --}}
@php
    $ar = $reportData['adjustment_report'];
    $as = $ar['summary'];
    $labels = \App\Support\DayEndReports::fieldLabels();
    $fmtField = fn ($f, $v) => \App\Support\DayEndReports::isNumeric($f) ? $num($v, $f === 'packs' ? 0 : 2) : ($v === null || $v === '' ? '-' : $v);
    $signed = fn ($n) => ($n > 0 ? '+' : ($n < 0 ? '−' : '')) . number_format(abs((float) $n), 2);
@endphp
<h2 style="{{ $h2 }}">📝 Sales Adjustments · සංශෝධන වාර්තාව <span style="font-size:12px;color:#777;font-weight:400;">({{ $reportData['adjustmentDate'] }})</span></h2>
@if ($as['total'] === 0)
<div style="background:#e6f4ea;border-left:5px solid #0a6b28;border-radius:8px;padding:14px 16px;font-size:14px;color:#0a3d1c;">✅ <strong>No printed bills were changed or deleted today.</strong> · අද මුද්‍රිත බිල්පත් කිසිවක් වෙනස් කර හෝ මකා නැත.</div>
@else
<div style="background:#fff4e0;border-left:5px solid #b26a00;border-radius:8px;padding:12px 16px;font-size:14px;color:#5a3700;line-height:1.6;">
⚠️ <strong>{{ $as['total'] }}</strong> change(s) to printed bills: <strong>{{ $as['edits'] }}</strong> edited, <strong>{{ $as['deletes'] }}</strong> deleted, across <strong>{{ $as['bills'] }}</strong> bill(s) and {{ $as['customers'] }} customer(s).
</div>
<table role="presentation" style="{{ $tbl }}margin-top:10px;">
<tr>
@foreach ([
    ['Net change to bills', $signed($as['net_change']), $as['net_change'] < 0 ? '#c40000' : '#0a6b28'],
    ['Value deleted', $num($as['value_deleted']), $as['value_deleted'] > 0 ? '#c40000' : '#0a3d1c'],
    ['Value reduced by edits', $num(max(0, $as['value_decreased'] - $as['value_deleted'])), '#b26a00'],
    ['Value increased', $num($as['value_increased']), '#0a6b28'],
] as $k)
<td style="width:25%;padding:4px;vertical-align:top;"><div style="{{ $card }}padding:10px;"><div style="font-size:11px;color:#6b6b6b;">{{ $k[0] }}</div><div style="font-size:16px;font-weight:700;color:{{ $k[2] }};margin-top:3px;">{{ $k[1] }}</div></div></td>
@endforeach
</tr>
</table>
<div style="font-size:12px;color:#555;margin:6px 0 4px;">Price changed: <strong>{{ $as['price_changes'] }}</strong> · Weight changed: <strong>{{ $as['weight_changes'] }}</strong> · Customer changed: <strong>{{ $as['customer_changes'] }}</strong></div>

@foreach ($ar['changes'] as $n => $ch)
@php
    $isDel = $ch['type'] === 'deleted';
    $badge = $isDel ? ['DELETED · මකා දැමූ', '#c40000', '#fdecec'] : ($ch['type'] === 'updated' ? ['EDITED · වෙනස් කළ', '#b26a00', '#fff4e0'] : ['ORIGINAL ONLY', '#555', '#f0f0f0']);
@endphp
<table style="{{ $tbl }}margin-top:14px;border:1px solid {{ $badge[1] }}33;">
<tr><td colspan="4" style="background:{{ $badge[2] }};padding:9px 10px;font-size:13px;border-bottom:1px solid {{ $badge[1] }}33;">
<span style="background:{{ $badge[1] }};color:#fff;border-radius:4px;padding:2px 7px;font-size:11px;font-weight:700;">{{ $badge[0] }}</span>
&nbsp;<strong>#{{ $n + 1 }} · Bill {{ $ch['bill_no'] ?: 'N/A' }}</strong> · {{ $ch['customer_code'] }} · {{ $ch['item_name'] }}
<div style="font-size:11px;color:#666;margin-top:4px;">Entered: {{ $ch['entered_at'] ?? '-' }} &nbsp;·&nbsp; Changed: {{ $ch['changed_at'] ?? '-' }}@if($ch['minutes_after_entry'] !== null && $ch['minutes_after_entry'] >= 0) &nbsp;·&nbsp; <strong>{{ $ch['minutes_after_entry'] >= 60 ? floor($ch['minutes_after_entry'] / 60) . 'h ' . ($ch['minutes_after_entry'] % 60) . 'm' : $ch['minutes_after_entry'] . ' min' }} after entry</strong>@endif</div>
</td></tr>
<tr><th style="{{ $th }}background:#555;">Field</th><th style="{{ $thr }}background:#555;">Before · පෙර</th><th style="{{ $thr }}background:#555;">After · පසු</th><th style="{{ $thr }}background:#555;">Change</th></tr>
@foreach ($labels as $field => $label)
@php
    $bv = $ch['before'][$field] ?? null;
    $av = $isDel ? null : ($ch['after'][$field] ?? null);
    $isChanged = $isDel || in_array($field, $ch['changed'], true);
    $diff = (!$isDel && $isChanged && \App\Support\DayEndReports::isNumeric($field) && $ch['before'] && $ch['after']) ? (float) $av - (float) $bv : null;
@endphp
<tr style="{{ $isChanged && !$isDel ? 'background:#fffbe6;' : '' }}">
<td style="{{ $td }}{{ $isChanged && !$isDel ? 'font-weight:700;' : 'color:#666;' }}">{{ $label }}</td>
<td style="{{ $tdr }}{{ $isDel ? 'text-decoration:line-through;color:#c40000;' : '' }}">{{ $ch['before'] ? $fmtField($field, $bv) : '-' }}</td>
<td style="{{ $tdr }}{{ $isChanged && !$isDel ? 'font-weight:700;color:#0a3d1c;' : '' }}">{{ $isDel ? '—' : ($ch['after'] ? $fmtField($field, $av) : '-') }}</td>
<td style="{{ $tdr }}color:{{ $diff !== null && $diff < 0 ? '#c40000' : '#0a6b28' }};">{{ $diff !== null ? $signed($diff) : ($isChanged && !$isDel ? 'changed' : '') }}</td>
</tr>
@endforeach
<tr><td style="{{ $tot }}background:{{ $badge[2] }};" colspan="3">Bill value impact · බිල් වටිනාකමට බලපෑම</td><td style="{{ $totr }}background:{{ $badge[2] }};color:{{ $ch['difference'] < 0 ? '#c40000' : '#0a6b28' }};">{{ $signed($ch['difference']) }}</td></tr>
</table>
@endforeach
@endif

{{-- ================= TREND ================= --}}
@if (count($c['trend']) > 0)
<h2 style="{{ $h2 }}">📈 Sales Trend · විකුණුම් ප්‍රවණතාව</h2>
<table role="presentation" style="{{ $tbl }}">
@foreach ($c['trend'] as $day)
<tr>
    <td style="padding:4px 8px 4px 0;font-size:12px;color:#6b6b6b;width:90px;white-space:nowrap;">{{ $day['date'] }}</td>
    <td style="padding:4px 0;"><div style="background:#b9dcc4;height:16px;border-radius:3px;width:{{ max(1, round($day['sales'] / $trendMax * 100)) }}%;"></div></td>
    <td style="padding:4px 0 4px 8px;font-size:12px;color:#444;text-align:right;width:120px;white-space:nowrap;">{{ $rs($day['sales']) }}</td>
</tr>
@endforeach
<tr>
    <td style="padding:4px 8px 4px 0;font-size:12px;font-weight:700;color:#0a3d1c;white-space:nowrap;">Today</td>
    <td style="padding:4px 0;"><div style="background:{{ $v['color'] }};height:16px;border-radius:3px;width:{{ max(1, round($t['sales'] / $trendMax * 100)) }}%;"></div></td>
    <td style="padding:4px 0 4px 8px;font-size:12px;font-weight:700;color:#0a3d1c;text-align:right;white-space:nowrap;">{{ $rs($t['sales']) }}</td>
</tr>
</table>
@endif

{{-- ================= TOP LISTS ================= --}}
<h2 style="{{ $h2 }}">🏅 Top Performers · ඉහළම කාර්ය සාධනය</h2>
<table role="presentation" style="{{ $tbl }}">
<tr><th style="{{ $th }}">Best-Selling Items · අයිතම</th><th style="{{ $thr }}">බර (kg)</th><th style="{{ $thr }}">මලු</th><th style="{{ $thr }}">එකතුව</th></tr>
@foreach ($s['top_items'] as $i => $item)
<tr><td style="{{ $td }}">{{ ['🥇','🥈','🥉'][$i] ?? '•' }} {{ $item['name'] }}</td><td style="{{ $tdr }}">{{ $num($item['weight']) }}</td><td style="{{ $tdr }}">{{ $num($item['packs'], 0) }}</td><td style="{{ $tdr }}">{{ $rs($item['total']) }}</td></tr>
@endforeach
</table>

<table role="presentation" style="{{ $tbl }}margin-top:14px;">
<tr><th style="{{ $th }}">Top Customers · පාරිභෝගිකයින්</th><th style="{{ $thr }}">බිල්</th><th style="{{ $thr }}">එකතුව</th></tr>
@foreach ($s['top_customers'] as $i => $cust)
<tr><td style="{{ $td }}">{{ ['🥇','🥈','🥉'][$i] ?? '•' }} {{ $cust['code'] }}@if($cust['name'] && $cust['name'] !== $cust['code']) <span style="color:#777;">({{ $cust['name'] }})</span>@endif</td><td style="{{ $tdr }}">{{ $cust['bills'] }}</td><td style="{{ $tdr }}">{{ $rs($cust['total']) }}</td></tr>
@endforeach
</table>

<table role="presentation" style="{{ $tbl }}margin-top:14px;">
<tr><th style="{{ $th }}">Top Suppliers · සැපයුම්කරුවන්</th><th style="{{ $thr }}">බර (kg)</th><th style="{{ $thr }}">ගොවි මුදල</th><th style="{{ $thr }}">කොමිස්</th></tr>
@foreach ($s['top_suppliers'] as $i => $sup)
<tr><td style="{{ $td }}">{{ ['🥇','🥈','🥉'][$i] ?? '•' }} {{ $sup['code'] }}</td><td style="{{ $tdr }}">{{ $num($sup['weight']) }}</td><td style="{{ $tdr }}">{{ $rs($sup['supplier_total']) }}</td><td style="{{ $tdr }}">{{ $rs($sup['commission']) }}</td></tr>
@endforeach
</table>

{{-- ================= PAYMENTS ================= --}}
<h2 style="{{ $h2 }}">💳 Payments · ගෙවීම්</h2>
<table role="presentation" style="{{ $tbl }}">
<tr><td style="{{ $td }}">Bills value · බිල්පත් වටිනාකම</td><td style="{{ $tdr }}font-weight:600;">{{ $rs($t['sales']) }}</td></tr>
<tr><td style="{{ $td }}">Cash received · ලැබුණු මුදල</td><td style="{{ $tdr }}font-weight:600;color:#0a6b28;">{{ $rs($t['cash_received']) }}</td></tr>
<tr><td style="{{ $td }}">Credit bills · ණය බිල්පත්</td><td style="{{ $tdr }}font-weight:600;">{{ $rs($t['credit_value']) }}</td></tr>
<tr><td style="{{ $tot }}">Still to collect · තවමත් ලැබිය යුතු</td><td style="{{ $totr }}">{{ $rs($t['balance_due']) }}</td></tr>
</table>
@if ($t['biggest_bill'])
<div style="font-size:13px;color:#555;margin-top:8px;">🧾 Biggest bill: <strong>{{ $t['biggest_bill']['customer_code'] }} / {{ $t['biggest_bill']['bill_no'] ?: 'N/A' }}</strong> - {{ $rs($t['biggest_bill']['total']) }}</div>
@endif

{{-- ================= 1. SUMMARY BY WEIGHT ================= --}}
<h2 style="{{ $h2 }}">1. බර අනුව වාර්තාව · Summary by Item</h2>
<table style="{{ $tbl }}">
<tr><th style="{{ $th }}">අයිතමය</th><th style="{{ $thr }}">බර (kg)</th><th style="{{ $thr }}">මලු</th><th style="{{ $thr }}">මලු කුලිය</th><th style="{{ $thr }}">ශුද්ධ එකතුව</th></tr>
@foreach ($reportData['sales'] as $sale)
<tr><td style="{{ $td }}"><strong>{{ $sale->item_name }}</strong></td><td style="{{ $tdr }}">{{ $num($sale->weight) }}</td><td style="{{ $tdr }}">{{ $num($sale->packs, 0) }}</td><td style="{{ $tdr }}">{{ $num($sale->packs * $sale->pack_cost) }}</td><td style="{{ $tdr }}">{{ $num($sale->total - ($sale->packs * $sale->pack_cost)) }}</td></tr>
@endforeach
<tr><td style="{{ $tot }}">මුළු එකතුව</td><td style="{{ $totr }}">{{ $num($reportData['totals']['total_weight']) }}</td><td style="{{ $totr }}">{{ $num($reportData['totals']['total_packs'], 0) }}</td><td style="{{ $totr }}">{{ $num($reportData['totals']['total_pack_cost']) }}</td><td style="{{ $totr }}">{{ $num($reportData['totals']['total_net_total']) }}</td></tr>
</table>

{{-- ================= 2. SUPPLIER REPORT ================= --}}
<h2 style="{{ $h2 }}">2. සැපයුම්කරු අනුව වාර්තාව · Supplier Report</h2>
@foreach ($reportData['supplier_report'] as $supplierCode => $records)
<div style="background:#f5f8f6;border-left:4px solid #004d00;padding:8px 12px;margin:14px 0 6px;font-size:14px;"><strong>සැපයුම්කරු: {{ $supplierCode ?: 'N/A' }}</strong></div>
<table style="{{ $tbl }}">
<tr><th style="{{ $th }}">අයිතමය</th><th style="{{ $th }}">ගනුදෙනුකරු</th><th style="{{ $thr }}">බර</th><th style="{{ $thr }}">මිල</th><th style="{{ $thr }}">එකතුව</th><th style="{{ $thr }}">ලාභ</th></tr>
@foreach ($records as $row)
<tr><td style="{{ $td }}">{{ $row->item_name }}</td><td style="{{ $td }}">{{ $row->customer_code }}</td><td style="{{ $tdr }}">{{ $num($row->SupplierWeight ?: $row->weight) }}</td><td style="{{ $tdr }}">{{ $num($row->SupplierPricePerKg) }}</td><td style="{{ $tdr }}">{{ $num($row->SupplierTotal) }}</td><td style="{{ $tdr }}">{{ $num($row->profit) }}</td></tr>
@endforeach
<tr><td style="{{ $tot }}" colspan="2">උප එකතුව</td><td style="{{ $totr }}">{{ $num($records->sum(fn ($r) => (float) ($r->SupplierWeight ?: $r->weight))) }}</td><td style="{{ $totr }}"></td><td style="{{ $totr }}">{{ $num($records->sum('SupplierTotal')) }}</td><td style="{{ $totr }}">{{ $num($records->sum('profit')) }}</td></tr>
</table>
@endforeach

{{-- ================= 3. CUSTOMER → BILL → ITEMS ================= --}}
<h2 style="{{ $h2 }}">3. විකුණුම් සාරාංශය · Customer → Bill → Items</h2>
@foreach ($reportData['grouped_sales'] as $customerCode => $bills)
<div style="background:#f5f8f6;border-left:4px solid #0a6b28;padding:8px 12px;margin:14px 0 6px;font-size:14px;">
    <strong>පාරිභෝගික: {{ $customerCode ?: 'N/A' }}</strong>
    @php $custName = $bills->flatten()->pluck('customer_name')->filter()->first(); @endphp
    @if ($custName && $custName !== $customerCode)<span style="color:#666;"> · {{ $custName }}</span>@endif
    <span style="float:right;color:#0a3d1c;font-weight:600;">{{ $rs($bills->flatten()->sum('total')) }}</span>
</div>
@foreach ($bills as $billNo => $sales)
<table style="{{ $tbl }}margin-bottom:8px;">
<tr><th style="{{ $th }}" colspan="2">බිල් අංකය: {{ $billNo ?: 'N/A' }}</th><th style="{{ $thr }}">බර</th><th style="{{ $thr }}">මිල</th><th style="{{ $thr }}">මලු</th><th style="{{ $thr }}">එකතුව</th></tr>
@foreach ($sales as $sale)
<tr><td style="{{ $td }}color:#777;">{{ $sale->code }}</td><td style="{{ $td }}">{{ $sale->item_name }}</td><td style="{{ $tdr }}">{{ $num($sale->weight) }}</td><td style="{{ $tdr }}">{{ $num($sale->price_per_kg) }}</td><td style="{{ $tdr }}">{{ $num($sale->packs, 0) }}</td><td style="{{ $tdr }}">{{ $num($sale->total) }}</td></tr>
@endforeach
<tr><td style="{{ $tot }}" colspan="5">එකතුව</td><td style="{{ $totr }}">{{ $num($sales->sum('total')) }}</td></tr>
</table>
@endforeach
@endforeach

{{-- ================= FOOTER ================= --}}
<div style="margin-top:30px;padding:16px;background:#f5f8f6;border-radius:8px;font-size:13px;color:#555;line-height:1.6;">
    📎 Attached (open in Excel): every sale line of the day ({{ $reportData['totalRecordsMoved'] }} records)@if(($reportData['adjustment_report']['summary']['total'] ?? 0) > 0) and every sales adjustment @endif.<br>
    All {{ $reportData['totalRecordsMoved'] }} records have been moved to sales history and the day is closed.
</div>
<div style="margin-top:18px;font-size:14px;color:#2b2b2b;">
    Thank you for another day of business! 🙏<br>
    <strong>{{ $shop }}</strong> · Automated Day End System
</div>

</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
