<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the "how did the shop do today" part of the day end email:
 * today's figures, how they compare with the previous trading days in
 * sales_histories, a verdict, highlights and the top items/customers/suppliers.
 *
 * Must run BEFORE today's sales are moved to history, so history holds only past days.
 */
class DayEndSummary
{
    /** How many past trading days to compare against. */
    private const HISTORY_DAYS = 30;

    public static function build(Collection $sales, string $date): array
    {
        $today = self::todayFigures($sales);
        $history = self::history($date);
        $comparison = self::compare($today, $history);
        $verdict = self::verdict($comparison);

        return [
            'today' => $today,
            'comparison' => $comparison,
            'verdict' => $verdict,
            'highlights' => self::highlights($today, $comparison, $verdict),
            'top_items' => self::topItems($sales),
            'top_customers' => self::topCustomers($sales),
            'top_suppliers' => self::topSuppliers($sales),
            'bills' => self::bills($sales),
        ];
    }

    private static function todayFigures(Collection $sales): array
    {
        $bills = self::bills($sales);
        $salesValue = (float) $sales->sum(fn ($s) => (float) $s->total);
        $billCount = $bills->count();

        return [
            'sales' => $salesValue,
            'weight' => (float) $sales->sum(fn ($s) => (float) $s->weight),
            'packs' => (float) $sales->sum(fn ($s) => (float) $s->packs),
            'commission' => (float) $sales->sum(fn ($s) => (float) $s->profit),
            'supplier_total' => (float) $sales->sum(fn ($s) => (float) $s->SupplierTotal),
            'lines' => $sales->count(),
            'bills' => $billCount,
            'customers' => $sales->pluck('customer_code')->filter()->unique()->count(),
            'suppliers' => $sales->pluck('supplier_code')->filter()->unique()->count(),
            'items' => $sales->pluck('item_code')->filter()->unique()->count(),
            'average_bill' => $billCount > 0 ? $salesValue / $billCount : 0.0,
            'cash_received' => (float) $bills->sum('given'),
            'credit_value' => (float) $bills->where('credit', true)->sum('total'),
            'balance_due' => (float) $bills->sum('balance'),
            'biggest_bill' => $bills->sortByDesc('total')->first(),
        ];
    }

    /** One row per customer bill. given_amount is stored per bill, so take its MAX like the other reports. */
    private static function bills(Collection $sales): Collection
    {
        return $sales
            ->groupBy(fn ($s) => ($s->customer_code ?: '-') . '/' . ($s->bill_no ?: '-'))
            ->map(function (Collection $rows, $key) {
                $first = $rows->first();
                $total = (float) $rows->sum(fn ($r) => (float) $r->total);
                $given = (float) $rows->max(fn ($r) => (float) ($r->given_amount ?? 0));

                return [
                    'key' => $key,
                    'customer_code' => $first->customer_code,
                    'customer_name' => $first->customer_name,
                    'bill_no' => $first->bill_no,
                    'lines' => $rows->count(),
                    'total' => $total,
                    'given' => $given,
                    'balance' => max(0.0, $total - $given),
                    'credit' => $rows->contains(fn ($r) => $r->credit_transaction === 'Y'),
                ];
            })
            ->sortBy('key')
            ->values();
    }

    /** Daily totals of the last trading days before $date, newest first. */
    private static function history(string $date): Collection
    {
        try {
            return DB::table('sales_histories')
                ->select('Date')
                ->selectRaw('SUM(total) AS sales, SUM(weight) AS weight, SUM(profit) AS commission, COUNT(DISTINCT bill_no) AS bills')
                ->whereNotNull('Date')
                ->where('Date', '<', $date)
                ->groupBy('Date')
                ->orderByDesc('Date')
                ->limit(self::HISTORY_DAYS)
                ->get()
                ->map(fn ($r) => [
                    'date' => (string) $r->Date,
                    'sales' => (float) $r->sales,
                    'weight' => (float) $r->weight,
                    'commission' => (float) $r->commission,
                    'bills' => (int) $r->bills,
                ]);
        } catch (\Throwable $e) {
            \Log::warning('Day end summary: could not read sales history: ' . $e->getMessage());
            return collect();
        }
    }

    private static function compare(array $today, Collection $history): array
    {
        $last7 = $history->take(7);
        $previous = $history->first();
        $best = $history->sortByDesc('sales')->first();

        $avg = fn (string $field) => $last7->count() > 0 ? (float) $last7->avg($field) : null;
        $pct = fn (float $now, ?float $then) => ($then !== null && $then > 0) ? (($now - $then) / $then) * 100 : null;

        $avgSales = $avg('sales');
        $avgWeight = $avg('weight');
        $avgCommission = $avg('commission');

        // Rank of today among the compared days (1 = best)
        $rank = $history->filter(fn ($d) => $d['sales'] > $today['sales'])->count() + 1;

        return [
            'days_compared' => $history->count(),
            'days_in_average' => $last7->count(),
            'previous' => $previous,
            'best' => $best,
            'avg_sales' => $avgSales,
            'avg_weight' => $avgWeight,
            'avg_commission' => $avgCommission,
            'sales_vs_avg' => $pct($today['sales'], $avgSales),
            'weight_vs_avg' => $pct($today['weight'], $avgWeight),
            'commission_vs_avg' => $pct($today['commission'], $avgCommission),
            'sales_vs_previous' => $previous ? $pct($today['sales'], $previous['sales']) : null,
            'rank' => $rank,
            'rank_out_of' => $history->count() + 1,
            'is_record' => $history->count() >= 3 && $best && $today['sales'] > $best['sales'],
            // Oldest → newest, today last, for the small bar chart
            'trend' => $last7->reverse()->values()->all(),
        ];
    }

    private static function verdict(array $c): array
    {
        $pct = $c['sales_vs_avg'];

        if ($c['is_record']) {
            return self::v('record', '🏆', 'Record day!', 'වාර්තාගත දවසක්!', '#0a6b28', '#e6f4ea',
                "Today's sales are the best of the last {$c['days_compared']} trading days. Outstanding work by the whole team!");
        }
        if ($pct === null) {
            return self::v('first', '🌱', 'Day closed successfully', 'දවස සාර්ථකව අවසන්', '#0a6b28', '#e6f4ea',
                'There are no earlier days in history to compare with yet. Here is everything the shop did today.');
        }
        if ($pct >= 15) {
            return self::v('excellent', '🌟', 'Excellent day!', 'ඉතා හොඳ දවසක්!', '#0a6b28', '#e6f4ea',
                sprintf('Sales were %s above the recent average. A really strong day for the shop.', self::pct($pct)));
        }
        if ($pct >= 3) {
            return self::v('good', '👍', 'Good day', 'හොඳ දවසක්', '#1e7e34', '#eaf6ec',
                sprintf('Sales were %s above the recent average. Business is moving in the right direction.', self::pct($pct)));
        }
        if ($pct >= -5) {
            return self::v('steady', '✅', 'Steady day', 'ස්ථාවර දවසක්', '#1a5fb4', '#e8f0fb',
                'Sales were right in line with the recent average. A solid, consistent day.');
        }
        if ($pct >= -20) {
            return self::v('quiet', '🌤️', 'A quieter day', 'මඳක් සන්සුන් දවසක්', '#b26a00', '#fff4e0',
                sprintf('Sales were %s below the recent average. Quieter days happen; the overall trend matters more.', self::pct(abs($pct))));
        }

        return self::v('slow', '🌧️', 'A slow day', 'සෙමින් ගිය දවසක්', '#b54708', '#fdeee6',
            sprintf('Sales were %s below the recent average. Worth a look at what was different today (supply, weather, market).', self::pct(abs($pct))));
    }

    private static function v(string $key, string $emoji, string $title, string $titleSi, string $color, string $bg, string $message): array
    {
        return compact('key', 'emoji', 'title', 'titleSi', 'color', 'bg', 'message');
    }

    private static function highlights(array $t, array $c, array $verdict): array
    {
        $h = [];

        if ($c['is_record']) {
            $h[] = "🏆 Highest sales of the last {$c['days_compared']} trading days.";
        } elseif ($c['days_compared'] >= 3 && $c['rank'] <= 3) {
            $h[] = "🥇 Ranked #{$c['rank']} out of the last {$c['rank_out_of']} trading days for sales.";
        }

        if ($c['sales_vs_avg'] !== null && $c['sales_vs_avg'] > 0) {
            $h[] = sprintf('📈 Sales up %s on the %d-day average (Rs %s).', self::pct($c['sales_vs_avg']), $c['days_in_average'], number_format($c['avg_sales'], 2));
        }
        if ($c['sales_vs_previous'] !== null && $c['sales_vs_previous'] > 0) {
            $h[] = sprintf('⬆️ %s more than the previous trading day (%s).', self::pct($c['sales_vs_previous']), $c['previous']['date']);
        }
        if ($c['commission_vs_avg'] !== null && $c['commission_vs_avg'] > 0) {
            $h[] = sprintf('💰 Commission earned was %s above average: Rs %s.', self::pct($c['commission_vs_avg']), number_format($t['commission'], 2));
        } elseif ($t['commission'] > 0) {
            $h[] = sprintf('💰 Commission earned today: Rs %s.', number_format($t['commission'], 2));
        }
        if ($c['weight_vs_avg'] !== null && $c['weight_vs_avg'] > 0) {
            $h[] = sprintf('📦 %s kg handled, %s more than usual.', number_format($t['weight'], 2), self::pct($c['weight_vs_avg']));
        }
        if ($t['sales'] > 0 && $t['cash_received'] > 0) {
            $h[] = sprintf('💵 Rs %s collected in cash (%s of the day\'s bills).', number_format($t['cash_received'], 2), self::pct(min(100, $t['cash_received'] / $t['sales'] * 100)));
        }
        $h[] = sprintf('🤝 Served %d customers with %d bills, supplied by %d farmers/suppliers.', $t['customers'], $t['bills'], $t['suppliers']);

        // On a quieter day, keep perspective without hiding the facts
        if (in_array($verdict['key'], ['quiet', 'slow'], true) && $c['avg_sales']) {
            $h[] = sprintf('📊 The %d-day average is still a healthy Rs %s per day.', $c['days_in_average'], number_format($c['avg_sales'], 2));
        }

        return $h;
    }

    private static function topItems(Collection $sales, int $limit = 5): Collection
    {
        return $sales->groupBy('item_code')->map(fn (Collection $rows) => [
            'name' => $rows->first()->item_name ?: $rows->first()->item_code,
            'weight' => (float) $rows->sum(fn ($r) => (float) $r->weight),
            'packs' => (float) $rows->sum(fn ($r) => (float) $r->packs),
            'total' => (float) $rows->sum(fn ($r) => (float) $r->total),
        ])->sortByDesc('total')->take($limit)->values();
    }

    private static function topCustomers(Collection $sales, int $limit = 5): Collection
    {
        return $sales->groupBy('customer_code')->map(fn (Collection $rows, $code) => [
            'code' => $code ?: '-',
            'name' => $rows->pluck('customer_name')->filter()->first(),
            'bills' => $rows->pluck('bill_no')->unique()->count(),
            'total' => (float) $rows->sum(fn ($r) => (float) $r->total),
        ])->sortByDesc('total')->take($limit)->values();
    }

    private static function topSuppliers(Collection $sales, int $limit = 5): Collection
    {
        return $sales->groupBy('supplier_code')->map(fn (Collection $rows, $code) => [
            'code' => $code ?: '-',
            'weight' => (float) $rows->sum(fn ($r) => (float) $r->SupplierWeight ?: (float) $r->weight),
            'supplier_total' => (float) $rows->sum(fn ($r) => (float) $r->SupplierTotal),
            'commission' => (float) $rows->sum(fn ($r) => (float) $r->profit),
        ])->sortByDesc('weight')->take($limit)->values();
    }

    public static function pct(float $value): string
    {
        return number_format($value, 1) . '%';
    }
}
