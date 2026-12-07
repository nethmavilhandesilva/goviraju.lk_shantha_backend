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

{{-- ================= 2. CUSTOMER → BILL → ITEMS ================= --}}
<h2 style="{{ $h2 }}">2. විකුණුම් සාරාංශය · Customer → Bill → Items</h2>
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

{{-- ================= 3. SUPPLIER REPORT ================= --}}
<h2 style="{{ $h2 }}">3. සැපයුම්කරු අනුව වාර්තාව · Supplier Report</h2>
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

{{-- ================= 4. ADJUSTMENTS ================= --}}
<h2 style="{{ $h2 }}">4. සංශෝධන වාර්තා · Adjustment Logs <span style="font-size:12px;color:#777;font-weight:400;">({{ $reportData['adjustmentDate'] }})</span></h2>
<table style="{{ $tbl }}">
<tr><th style="{{ $th }}">කේතය</th><th style="{{ $th }}">අයිතමය</th><th style="{{ $thr }}">බර</th><th style="{{ $thr }}">මිල</th><th style="{{ $thr }}">මලු</th><th style="{{ $th }}">ස්ථානය</th></tr>
@forelse ($reportData['adjustments'] as $adj)
@php $statusColor = $adj->type === 'original' ? '#0a6b28' : ($adj->type === 'updated' ? '#c1a000' : '#c40000'); @endphp
<tr><td style="{{ $td }}">{{ $adj->code }}</td><td style="{{ $td }}">{{ $adj->item_name }}</td><td style="{{ $tdr }}">{{ $adj->weight }}</td><td style="{{ $tdr }}">{{ $num($adj->price_per_kg) }}</td><td style="{{ $tdr }}">{{ $adj->packs }}</td><td style="{{ $td }}color:{{ $statusColor }};font-weight:700;">{{ strtoupper($adj->type) }}</td></tr>
@empty
<tr><td style="{{ $td }}text-align:center;color:#777;" colspan="6">✅ සංශෝධන නොමැත · No adjustments</td></tr>
@endforelse
</table>

{{-- ================= FOOTER ================= --}}
<div style="margin-top:30px;padding:16px;background:#f5f8f6;border-radius:8px;font-size:13px;color:#555;line-height:1.6;">
    📎 Every sale line of the day ({{ $reportData['totalRecordsMoved'] }} records) is attached as a CSV file that opens in Excel.<br>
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
