<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Extra sections of the day end email:
 *  - the day end cash report (same figures as the financial report screen)
 *  - a detailed sales adjustment report (before → after for every change to a printed bill)
 */
class DayEndReports
{
    /**
     * Same calculation as the financial report screen (FinancialReport.jsx).
     *
     * @param array      $f           ReportController2::financialData()
     * @param float|null $openingCash drawer cash at the start of the day (null = not entered)
     */
    public static function cash(array $f, ?float $openingCash): array
    {
        $loanRows = collect($f['loanRows'] ?? []);
        $loansReceived = (float) $loanRows->sum(fn ($r) => abs((float) ($r['received'] ?? 0)));
        $loansPaid = (float) $loanRows->sum(fn ($r) => abs((float) ($r['paid'] ?? 0)));

        $salesTotal = (float) ($f['salesTotal'] ?? 0);
        $supplierTotal = (float) ($f['supplierTotalCost'] ?? 0);
        $kuliyaTotal = (float) ($f['kuliyaTotal'] ?? 0);
        $opening = (float) ($openingCash ?? 0);

        $totalReceived = $salesTotal + $opening + $loansReceived;
        $totalPaid = $supplierTotal + $kuliyaTotal + $loansPaid;
        $cashInHand = $totalReceived - $totalPaid;

        return [
            'sales_total' => $salesTotal,
            'supplier_total' => $supplierTotal,
            'commission' => (float) ($f['commissionProfit'] ?? 0),
            'kuliya_total' => $kuliyaTotal,
            'opening_cash' => $opening,
            'opening_cash_entered' => $openingCash !== null,
            'loan_rows' => $loanRows->map(fn ($r) => [
                'description' => $r['description'] ?? '',
                'received' => isset($r['received']) && $r['received'] !== null ? abs((float) $r['received']) : null,
                'paid' => isset($r['paid']) && $r['paid'] !== null ? abs((float) $r['paid']) : null,
            ])->all(),
            'loans_received' => $loansReceived,
            'loans_paid' => $loansPaid,
            'total_received' => $totalReceived,
            'total_paid' => $totalPaid,
            'cash_in_hand' => $cashInHand,
            // cash without the kuliya taken off (cash in hand already takes it off as paid out)
            'cash_in_hand_less_kuliya' => $cashInHand + $kuliyaTotal,
            'total_damages' => (float) ($f['totalDamages'] ?? 0),
            'total_old_loans' => (float) ($f['totalOldLoans'] ?? 0),
            'total_today_loans' => abs((float) ($f['totaltodayLoans'] ?? 0)),
            'total_qty_sold' => (float) ($f['totalQtySold'] ?? 0),
            'total_bills_printed' => (int) ($f['totalBillsPrinted'] ?? 0),
            'first_bill_time' => $f['firstBillTime'] ?? 'N/A',
            'first_bill_no' => $f['firstBillNo'] ?? 'N/A',
            'last_bill_time' => $f['lastBillTime'] ?? 'N/A',
            'last_bill_no' => $f['lastBillNo'] ?? 'N/A',
        ];
    }

    /** Fields compared between the original and the changed record. */
    private const FIELDS = [
        'customer_code' => 'Customer · පාරිභෝගික',
        'supplier_code' => 'Supplier · සැපයුම්කරු',
        'item_name' => 'Item · අයිතමය',
        'weight' => 'Weight · බර',
        'price_per_kg' => 'Price/kg · මිල',
        'packs' => 'Packs · මලු',
        'total' => 'Total · එකතුව',
        'kuliya' => 'Kuliya · කුලිය',
    ];

    private const NUMERIC = ['weight', 'price_per_kg', 'packs', 'total', 'kuliya'];

    /**
     * Sales adjustments are logged in pairs when a printed bill is changed:
     * an 'original' row (before) followed by an 'updated' or 'deleted' row.
     * Pair them up and work out exactly what changed and the money impact.
     */
    public static function adjustments(Collection $adjustments): array
    {
        $rows = $adjustments->sortBy(fn ($a) => [(string) $a->created_at, (int) $a->id])->values();

        $pendingOriginals = []; // unmatched 'original' rows, oldest first
        $changes = [];

        foreach ($rows as $row) {
            if ($row->type === 'original') {
                $pendingOriginals[] = $row;
                continue;
            }

            // The original logged just before this change, preferably for the same bill
            $matchIndex = null;
            for ($i = count($pendingOriginals) - 1; $i >= 0; $i--) {
                if ((string) $pendingOriginals[$i]->bill_no === (string) $row->bill_no) {
                    $matchIndex = $i;
                    break;
                }
            }
            if ($matchIndex === null && count($pendingOriginals) > 0) {
                $matchIndex = count($pendingOriginals) - 1;
            }

            $before = null;
            if ($matchIndex !== null) {
                $before = $pendingOriginals[$matchIndex];
                array_splice($pendingOriginals, $matchIndex, 1);
            }

            $changes[] = self::change($before, $row);
        }

        // Originals without a matching change (should not happen, but never hide them)
        foreach ($pendingOriginals as $orphan) {
            $changes[] = self::change($orphan, null);
        }

        usort($changes, fn ($a, $b) => strcmp((string) $a['changed_at'], (string) $b['changed_at']));

        $changes = collect($changes);
        $edits = $changes->where('type', 'updated');
        $deletes = $changes->where('type', 'deleted');

        return [
            'changes' => $changes->values()->all(),
            'summary' => [
                'total' => $changes->count(),
                'edits' => $edits->count(),
                'deletes' => $deletes->count(),
                'bills' => $changes->pluck('bill_no')->filter()->unique()->count(),
                'customers' => $changes->pluck('customer_code')->filter()->unique()->count(),
                'price_changes' => $edits->filter(fn ($c) => in_array('price_per_kg', $c['changed'], true))->count(),
                'weight_changes' => $edits->filter(fn ($c) => in_array('weight', $c['changed'], true))->count(),
                'customer_changes' => $edits->filter(fn ($c) => in_array('customer_code', $c['changed'], true))->count(),
                'value_deleted' => (float) $deletes->sum(fn ($c) => abs($c['difference'])),
                'value_increased' => (float) $changes->filter(fn ($c) => $c['difference'] > 0)->sum('difference'),
                'value_decreased' => (float) $changes->filter(fn ($c) => $c['difference'] < 0)->sum(fn ($c) => abs($c['difference'])),
                'net_change' => (float) $changes->sum('difference'),
            ],
        ];
    }

    private static function change($before, $after): array
    {
        $ref = $after ?? $before;
        $type = $after ? $after->type : 'original_only';

        $pick = function ($r) {
            if (!$r) return null;
            $out = [];
            foreach (array_keys(self::FIELDS) as $f) {
                $out[$f] = $r->{$f};
            }
            return $out;
        };

        $b = $pick($before);
        $a = $type === 'deleted' ? null : $pick($after);

        $changed = [];
        if ($b && $a) {
            foreach (array_keys(self::FIELDS) as $f) {
                $same = in_array($f, self::NUMERIC, true)
                    ? abs((float) $b[$f] - (float) $a[$f]) < 0.005
                    : trim((string) $b[$f]) === trim((string) $a[$f]);
                if (!$same) {
                    $changed[] = $f;
                }
            }
        }

        if ($type === 'deleted') {
            $difference = -(float) (($b ?? $pick($after))['total'] ?? 0);
            $b = $b ?? $pick($after);
        } elseif ($b && $a) {
            $difference = (float) $a['total'] - (float) $b['total'];
        } else {
            $difference = 0.0;
        }

        $enteredAt = $before->original_created_at ?? $ref->original_created_at ?? null;
        $changedAt = $ref->created_at;

        $minutesAfter = null;
        if ($enteredAt && $changedAt) {
            try {
                $minutesAfter = (int) round(\Carbon\Carbon::parse($enteredAt)->diffInMinutes(\Carbon\Carbon::parse($changedAt), false));
            } catch (\Throwable $e) {
                $minutesAfter = null;
            }
        }

        return [
            'type' => $type,
            'bill_no' => $ref->bill_no,
            'customer_code' => $ref->customer_code,
            'item_name' => $ref->item_name,
            'entered_at' => $enteredAt ? \Carbon\Carbon::parse($enteredAt)->setTimezone('Asia/Colombo')->format('Y-m-d H:i') : null,
            'changed_at' => $changedAt ? \Carbon\Carbon::parse($changedAt)->setTimezone('Asia/Colombo')->format('Y-m-d H:i') : null,
            'minutes_after_entry' => $minutesAfter,
            'before' => $b,
            'after' => $a,
            'changed' => $changed,
            'difference' => $difference,
        ];
    }

    public static function fieldLabels(): array
    {
        return self::FIELDS;
    }

    public static function isNumeric(string $field): bool
    {
        return in_array($field, self::NUMERIC, true);
    }
}
