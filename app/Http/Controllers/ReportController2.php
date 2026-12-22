<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Setting;
use App\Models\IncomeExpenses;
use App\Models\Sale;
use App\Models\SalesHistory;
use App\Models\Customer;
use App\Models\GrnEntry;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class ReportController2 extends Controller
{
   public function getFinancialData(Request $request)
{
    try {
        $from = $request->query('start_date');
        $to = $request->query('end_date');
        $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        if (!$valid($from) || !$valid($to)) {
            $from = $to = null;
        } elseif ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $data = $this->financialData($from, $to);
        // Drawer cash saved for the open working day (null = not entered yet)
        $data['openingCash'] = $from ? null : self::savedOpeningCash();

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Error generating financial report: ' . $e->getMessage()
        ], 500);
    }
}

/** The open working day (Y-m-d), as set by "start day". */
public static function workingDate(): string
{
    $row = Setting::where('key', 'last_day_started_date')->first();
    return $row && $row->value ? Carbon::parse($row->value)->format('Y-m-d') : Carbon::now()->format('Y-m-d');
}

/** Drawer cash saved for the open working day, or null when none was entered. */
public static function savedOpeningCash(): ?float
{
    if (!\Illuminate\Support\Facades\Schema::hasTable('day_opening_cash')) {
        return null;
    }
    $amount = DB::table('day_opening_cash')->where('date', self::workingDate())->value('amount');
    return $amount === null ? null : (float) $amount;
}

/** Save the drawer cash typed on the report for the open working day. */
public function saveOpeningCash(Request $request)
{
    $validated = $request->validate(['amount' => 'required|numeric']);
    $date = self::workingDate();
    DB::table('day_opening_cash')->updateOrInsert(
        ['date' => $date],
        ['amount' => (float) $validated['amount'], 'updated_at' => now(), 'created_at' => now()]
    );

    return response()->json(['success' => true, 'date' => $date, 'amount' => (float) $validated['amount']]);
}

/**
 * Figures of the financial (day end cash) report for the open day, or for a date range
 * ($from..$to, Y-m-d): past days are read from sales history, the open day from sales.
 * Also used by the day end email, so it must be called before sales move to history.
 */
public function financialData(?string $from = null, ?string $to = null): array
{
        // Fetch dates from Setting table
        $dates = Setting::pluck('value')->toArray();
        $range = $from && $to;

        // Income/expenses of the open day, or of the chosen dates
        $incomeQuery = fn () => $range
            ? IncomeExpenses::whereBetween('Date', [$from, $to])
            : IncomeExpenses::whereIn('Date', $dates);

        // Sales of the open day, or of the chosen dates (open day in sales, earlier days in history)
        $salesQueries = fn () => $range
            ? [Sale::whereBetween('Date', [$from, $to]), SalesHistory::whereBetween('Date', [$from, $to])]
            : [Sale::query()];
        $salesSum = fn ($expr) => array_sum(array_map(fn ($q) => (float) $q->sum($expr), $salesQueries()));

        $records = $incomeQuery()
            ->select('Date', 'customer_id', 'customer_short_name', 'supplier_code', 'bill_no', 'description', 'amount', 'loan_type')
            ->orderBy('Date')->orderBy('id')
            ->get();

        // Customer codes of loans saved with only the customer id
        $customerCodes = Customer::whereIn('id', $records->pluck('customer_id')->filter()->unique())
            ->pluck('short_name', 'id');

        $reportData = [];
        $loanRows = [];
        $totalDr = 0;
        $totalCr = 0;

        // 🧾 Balance row
        $balanceRow = DB::table('settings')
            ->where('key', 'last_day_started_date')
            ->first();

        if ($balanceRow) {
            $balanceValue = isset($balanceRow->Balance) ? $balanceRow->Balance : 
                           (isset($balanceRow->value) ? $balanceRow->value : 0);
            
            $reportData[] = [
                'description' => 'Balance As At ' . ($balanceRow->created_at ? 
                                 Carbon::parse($balanceRow->created_at)->format('Y-m-d') : 
                                 Carbon::now()->format('Y-m-d')),
                'dr' => (float)$balanceValue,
                'cr' => null
            ];
            $totalDr += (float)$balanceValue;
        }

        // 💵 Income/Expenses entries
        foreach ($records as $record) {
            $dr = null;
            $cr = null;

            // Customer code (customer loans) or farmer code (farmer loans), then bill no and description
            $code = $record->customer_short_name
                ?: ($record->customer_id ? ($customerCodes[$record->customer_id] ?? '') : '')
                ?: ($record->supplier_code ?: '');
            $desc = trim($code . (!empty($record->bill_no) ? " ({$record->bill_no})" : ''));
            $desc = $desc !== '' ? "{$desc} - {$record->description}" : (string) $record->description;

            if (in_array($record->loan_type, ['old', 'farmer_old', 'ingoing'])) {
                $dr = (float)$record->amount;
                $totalDr += (float)$record->amount;
            } elseif (in_array($record->loan_type, ['today', 'farmer_today', 'outgoing'])) {
                $cr = (float)$record->amount;
                $totalCr += (float)$record->amount;
            }

            $reportData[] = [
                'description' => $desc,
                'dr' => $dr,
                'cr' => $cr
            ];

            if ($dr !== null || $cr !== null) {
                $loanRows[] = [
                    'date' => $record->Date ? Carbon::parse($record->Date)->format('Y-m-d') : null,
                    'code' => $code,
                    'description' => $desc,
                    'received' => $dr,
                    'paid' => $cr
                ];
            }
        }

        // 🧮 Sales Total: sale value + bag charge (packs x pack cost) + kuliya, worked out from each
        // record's figures (the stored `total` does not always include the bags and never the kuliya)
        $salesTotal = $salesSum(DB::raw('COALESCE(weight, 0) * COALESCE(price_per_kg, 0) + COALESCE(packs, 0) * COALESCE(CustomerPackCost, 0) + COALESCE(Kuliya, 0)'));
        $totalDr += (float)$salesTotal;
        $reportData[] = [
            'description' => 'Sales Total',
            'dr' => (float)$salesTotal,
            'cr' => null
        ];

        // 💰 Paid to farmers: farmer total + the bags (packs x pack cost), as on the supplier bill
        $supplierTotalCost = $salesSum(DB::raw('COALESCE(SupplierTotal, 0) + COALESCE(packs, 0) * COALESCE(CustomerPackCost, 0)'));
        $totalCr += (float)$supplierTotalCost; // This is an expense, so it goes to Cr (payments) column
        $reportData[] = [
            'description' => 'සැපයුම්කරු පිරිවැය:',
            'dr' => null,
            'cr' => (float)$supplierTotalCost
        ];

        // 💰 Commission income: sales total minus what farmers get minus the kuliya passed on
        $kuliyaTotal = $salesSum('Kuliya');
        $commissionProfit = (float)$salesTotal - (float)$supplierTotalCost - $kuliyaTotal;

        // 💰 Profit Calculation
        $sales = collect($salesQueries())->flatMap(fn ($q) => $q->get());
        $saleCodes = $sales->pluck('code')->unique()->filter();

        $grnEntriesMap = GrnEntry::whereIn('code', $saleCodes)
            ->get()
            ->keyBy('code');

        $totalProfit = 0;
        $profitDetails = [];

        foreach ($sales as $sale) {
            $grnEntry = $grnEntriesMap->get($sale->code);

            $costPrice = $grnEntry ? $grnEntry->BP : null;

            if (
                !is_null($sale->price_per_kg) &&
                $sale->price_per_kg > 0 &&
                !is_null($costPrice) &&
                $costPrice > 0 &&
                !is_null($sale->weight) &&
                $sale->weight > 0
            ) {
                $profitPerRecord = ($sale->price_per_kg - $costPrice) * $sale->weight;
                $totalProfit += $profitPerRecord;

                $profitDetails[] = [
                    'bill_no' => $sale->bill_no,
                    'item_name' => $sale->item_name,
                    'weight' => $sale->weight,
                    'selling_price_per_kg' => $sale->price_per_kg,
                    'cost_price_per_kg' => $costPrice,
                    'profit' => $profitPerRecord
                ];
            }
        }

        // 💥 Total Damages
        $totalDamages = GrnEntry::select(DB::raw('SUM(wasted_weight * PerKGPrice) as total'))
            ->first()->total ?? 0;

        // 🏦 Loans
        $totalOldLoans = $incomeQuery()
            ->where('loan_type', 'old')
            ->sum('amount');

        $totaltodayLoans = $incomeQuery()
            ->where('loan_type', 'today')
            ->sum('amount');

        // 🧾 Sales Info
        $totalQtySold = $salesSum('weight');
        $totalBillsPrinted = $sales->pluck('bill_no')->filter(fn ($b) => $b !== null && $b !== '')->unique()->count();

        // 🕓 First and Last Bill Printed Time
        $printedBills = $sales->where('bill_printed', 'Y')->sortBy(fn ($s) => (string) $s->FirstTimeBillPrintedOn)->values();
        $firstBill = $printedBills->first();
        $lastBill = $printedBills->last();

        $firstBillTime = $firstBill && $firstBill->FirstTimeBillPrintedOn ? 
            Carbon::parse($firstBill->FirstTimeBillPrintedOn)->setTimezone('Asia/Colombo')->format('h:i A') : 
            'N/A';
            
        $lastBillTime = $lastBill && $lastBill->FirstTimeBillPrintedOn ? 
            Carbon::parse($lastBill->FirstTimeBillPrintedOn)->setTimezone('Asia/Colombo')->format('h:i A') : 
            'N/A';

        $firstBillNo = $firstBill ? $firstBill->bill_no : 'N/A';
        $lastBillNo = $lastBill ? $lastBill->bill_no : 'N/A';

        // Company Name
        $companyName = Setting::where('key', 'CompanyName')->first();
        $companyName = $companyName ? $companyName->value : 'Default Company';

        // Setting Date
        $settingDate = Setting::orderBy('created_at', 'desc')->first();
        $settingDateValue = $settingDate ? $settingDate->value : Carbon::now()->format('Y-m-d H:i');

        // Customer bills not printed yet (held ones and lines never sent to print): their money is not
        // in the drawer. Counted the same way as in Sales Total: value + packs x pack cost + kuliya.
        $unprintedBillsTotal = (float) Sale::where(function ($q) {
                $q->where('bill_printed', '<>', 'Y')->orWhereNull('bill_printed');
            })
            ->sum(DB::raw('COALESCE(weight, 0) * COALESCE(price_per_kg, 0) + COALESCE(packs, 0) * COALESCE(CustomerPackCost, 0) + COALESCE(Kuliya, 0)'));

        // Supplier amounts not on a printed supplier bill yet: not paid out of the drawer.
        // Counted as in the supplier cost above (and on the supplier bill): farmer total + packs x pack cost.
        $unprintedSupplierTotal = (float) Sale::where(function ($q) {
                $q->where('supplier_bill_printed', '<>', 'Y')->orWhereNull('supplier_bill_printed');
            })
            ->sum(DB::raw('COALESCE(SupplierTotal, 0) + COALESCE(packs, 0) * COALESCE(CustomerPackCost, 0)'));

        return [
                'unprintedBillsTotal' => $unprintedBillsTotal,
                'unprintedSupplierTotal' => $unprintedSupplierTotal,
                'reportData' => $reportData,
                'totalDr' => $totalDr,
                'totalCr' => $totalCr,
                'salesTotal' => (float)$salesTotal,
                'supplierTotalCost' => (float)$supplierTotalCost, // NEW: Add this to response
                'commissionProfit' => $commissionProfit,
                'kuliyaTotal' => $kuliyaTotal,
                'loanRows' => $loanRows,
                'totalProfit' => $totalProfit,
                'profitDetails' => $profitDetails,
                'totalDamages' => (float)$totalDamages,
                'totalOldLoans' => (float)$totalOldLoans,
                'totaltodayLoans' => (float)$totaltodayLoans,
                'totalQtySold' => (float)$totalQtySold,
                'totalBillsPrinted' => $totalBillsPrinted,
                'firstBillTime' => $firstBillTime,
                'lastBillTime' => $lastBillTime,
                'firstBillNo' => $firstBillNo,
                'lastBillNo' => $lastBillNo,
                'companyName' => $companyName,
                'settingDate' => $settingDateValue,
                'range' => $range ? ['start' => $from, 'end' => $to] : null,
        ];
}
    
public function getValue()
{
    // Assuming you want the first record's value
    $setting = Setting::first();
    
    if ($setting) {
        return response()->json(['value' => $setting->value]);
    }
    
    return response()->json(['value' => ''], 404);
}
}