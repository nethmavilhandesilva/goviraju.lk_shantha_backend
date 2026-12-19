<?php

namespace App\Http\Controllers;

use App\Mail\DayEndWeightReportMail;
use App\Mail\CustomerBillMail;
use Illuminate\Support\Facades\Mail;
use App\Models\GrnEntry;
use App\Models\Supplier;
use App\Models\Sale;
use App\Models\Item;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log; // Make sure Log is imported
use App\Models\Salesadjustment;
use App\Models\SalesHistory;
use Carbon\Carbon;
use App\Models\Setting;
use App\Models\CustomersLoan;
use Illuminate\Http\JsonResponse;
use App\Models\Commission;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Twilio\Rest\Client;
use TextLK\SMS\TextLKSMSMessage;
/* 
    SalesEntryController handles CRUD operations for sales entries,
    including complex logic for commission calculation, price updates,
    and maintaining sales adjustment history.
*/
class SalesEntryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        try {
            $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }

            // ✅ Start query
            $query = Sale::with(['customer']);

            // 🔐 Apply filter ONLY for role = User
            if ($currentUser->role === 'User') {
                $query->where('UniqueCode', $currentUser->dataCode());
            }

            // Each sale is sent once: the billing screen polls this, so the response must stay
            // small (the old printed_sales / unprinted_sales copies tripled it and were unused).
            return response()->json([
                'sales' => $query->get(),
            ]);

        } catch (\Exception $e) {
            Log::error('SalesEntryController@index FAILED', [
                'message' => $e->getMessage(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'error' => 'Failed to fetch sales data.'
            ], 500);
        }
    }
    public function create()
    {
        $suppliers = Supplier::all();
        $items = GrnEntry::select('item_name', 'item_code', 'code')
            ->where('is_hidden', 0) // Add the condition here
            ->distinct()
            ->get();
        $entries = GrnEntry::where('is_hidden', 0)->get();

        // Fetch all items with pack_cost to create a lookup array
        $itemsWithPackCost = Item::select('no', 'pack_due')->get();
        $itemPackCosts = [];
        foreach ($itemsWithPackCost as $item) {
            $itemPackCosts[$item->no] = $item->pack_due;
        }

        // Fetch ALL sales records to display
        $sales = Sale::where('Processed', 'N')->get();

        // Add pack_cost to each sale
        foreach ($sales as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        $customers = Customer::all();
        $totalSum = $sales->sum('total'); // Sum will now be for all displayed sales

        $unprocessedSales = Sale::whereIn('Processed', ['Y', 'N']) // Include both processed and unprocessed
            ->get();

        // Add pack_cost to each unprocessed sale
        foreach ($unprocessedSales as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        $salesPrinted = Sale::where('bill_printed', 'Y')
            ->orderBy('created_at', 'desc')
            ->orderBy('bill_no') // Or ->orderBy('created_at') for chronological order
            ->get()
            ->groupBy('customer_code');

        // Add pack_cost to each printed sale
        foreach ($salesPrinted as $customerSales) {
            foreach ($customerSales as $sale) {
                $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
            }
        }

        $totalUnprocessedSum = $unprocessedSales->sum('total');

        $salesNotPrinted = Sale::where('bill_printed', 'N')
            ->orderBy('customer_code')
            ->get()
            ->groupBy('customer_code');

        // Add pack_cost to each not printed sale
        foreach ($salesNotPrinted as $customerSales) {
            foreach ($customerSales as $sale) {
                $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
            }
        }

        $billDate = Setting::value('value');

        // Calculate total for unprocessed sales
        $totalUnprintedSum = Sale::where('bill_printed', 'N')->sum('total');

        $lastDayStartedSetting = Setting::where('key', 'last_day_started_date')->first();
        $lastDayStartedDate = $lastDayStartedSetting ? Carbon::parse($lastDayStartedSetting->value) : null;

        $nextDay = $lastDayStartedDate ? $lastDayStartedDate->addDay() : Carbon::now();

        $codes = Sale::select('code')
            ->distinct()
            ->orderBy('code')
            ->get();

        // Create salesArray with pack_cost for JavaScript
        $salesArray = Sale::all();
        foreach ($salesArray as $sale) {
            $sale->pack_due = $itemPackCosts[$sale->item_code] ?? 0;
        }

        return view('dashboard', compact(
            'suppliers',
            'items',
            'entries',
            'sales',
            'customers',
            'totalSum',
            'unprocessedSales',
            'salesPrinted',
            'totalUnprocessedSum',
            'salesNotPrinted',
            'totalUnprintedSum',
            'nextDay',
            'codes',
            'billDate',
            'salesArray',
            'itemsWithPackCost'
        ));
    }
    /** Validation rules for one sales line (single save and batch save use the same rules) */
    private function saleLineRules(): array
    {
        return [
            'supplier_code' => 'required|string|max:255',
            'customer_code' => 'required|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'item_code' => 'required|string|exists:items,no',
            'item_name' => 'required|string|max:255',
            'weight' => 'required|numeric',
            'price_per_kg' => 'required|numeric',
            'pack_due' => 'nullable|numeric',
            'total' => 'required|numeric',
            'packs' => 'required|numeric',
            'given_amount' => 'nullable|numeric',
            'bill_no' => 'nullable|string|max:255',
            'bill_printed' => 'nullable|string|in:N,Y',
            'kuliya' => 'nullable|numeric',  // ← ADD THIS LINE
            'less_one_kg' => 'nullable|boolean', // tick: 1 kg less and Rs. 100 more pack cost
        ];
    }

    /**
     * Saves one sales line: merges into the open zero-price line of the same customer, item and
     * supplier, or creates a new sale. Runs inside the caller's transaction.
     * Returns the saved (or merged) sale.
     */
    private function storeLine(array $validated, bool $hasKuliya, ?string $ip): Sale
    {
        $item = Item::where('no', $validated['item_code'])->first();
        if (!$item) {
            throw new \RuntimeException('Item not found.');
        }

        // --- CALCULATION LOGIC ---
        $bagWeightPerUnit = (float) ($item->bag_real_price ?? 0);
        $numPacks = (int) $validated['packs'];
        $pricePerKg = (float) $validated['price_per_kg'];

        $totalBagWeight = $bagWeightPerUnit * $numPacks;
        $incomingNetWeight = (float) $validated['weight'] - $totalBagWeight;
        $ticked = (bool) ($validated['less_one_kg'] ?? false);
        $extraPackCost = $ticked ? Sale::TICK_PACK_COST : 0;
        if ($ticked) {
            $incomingNetWeight = max(round($incomingNetWeight - Sale::TICK_KG, 3), 0);
        }
        $recalculatedIncomingTotal = $incomingNetWeight * $pricePerKg;

        // --- KULIYA CALCULATION (USE CUSTOM VALUE IF PROVIDED) ---
        $kuliya = $hasKuliya
            ? (float) $validated['kuliya']
            : $this->calculateKuliya($validated['item_code'], $validated['item_name'], $incomingNetWeight, $numPacks);

        $billPrinted = $validated['bill_printed'] ?? null;

        $currentEntry = [
            'time' => now('Asia/Colombo')->format('h:i A'),
            'weight' => (float) $validated['weight'],
            'packs' => $numPacks
        ];

        $shouldCheckForUpdate =
            ($billPrinted === null || $billPrinted === 'N') &&
            $pricePerKg == 0;

        if ($shouldCheckForUpdate) {
            $existingSale = Sale::where('customer_code', strtoupper($validated['customer_code']))
                ->where('item_code', $validated['item_code'])
                ->where('supplier_code', $validated['supplier_code'])
                ->where(function ($query) {
                    $query->where('bill_printed', 'N')->orWhereNull('bill_printed');
                })
                ->where('price_per_kg', 0)
                ->where('extra_pack_cost', $extraPackCost) // a ticked line has another pack cost
                ->where('Processed', 'N')
                ->orderBy('created_at', 'desc')
                ->first();

            if ($existingSale) {
                $newWeight = $existingSale->weight + $incomingNetWeight;
                $newPacks = $existingSale->packs + $numPacks;

                $newTotal = $newWeight * 0;

                // --- KULIYA CALCULATION FOR UPDATE (USE CUSTOM OR CALCULATE) ---
                $updatedKuliya = $hasKuliya
                    ? (float) $validated['kuliya']
                    : $this->calculateKuliya($validated['item_code'], $validated['item_name'], $newWeight, $newPacks);

                $history = $existingSale->breakdown_history;
                if (is_string($history)) {
                    $history = json_decode($history, true);
                }
                if (!is_array($history)) {
                    $history = [
                        [
                            'time' => $existingSale->created_at->format('h:i A'),
                            'weight' => (float) $existingSale->weight,
                            'packs' => (int) $existingSale->packs
                        ]
                    ];
                }

                $history[] = $currentEntry;

                $existingSale->update([
                    'weight' => $newWeight,
                    'packs' => $newPacks,
                    'total' => $newTotal,
                    'SupplierTotal' => 0,
                    'profit' => 0,
                    'breakdown_history' => $history,
                    'bag_real_weight' => $bagWeightPerUnit,
                    'Kuliya' => $updatedKuliya,
                    'updated_at' => now(),
                ]);

                return $existingSale->fresh();
            }
        }

        // ---------- COMMISSION & PROFIT ----------
        $commissionAmount = 0.00;

        $commissionAmount = $this->findCommissionAmount($validated['item_code'], $validated['supplier_code'], $pricePerKg);

        $customerPackCost = ($item->pack_cost ?? 0) + $extraPackCost;
        $customerPackLabour = $item->pack_due ?? 0;

        $supplierPricePerKg = abs($pricePerKg - $commissionAmount);

        $supplierTotal = $incomingNetWeight * $supplierPricePerKg;
        // Commission earned only: the bag charge is not profit
        $profit = $incomingNetWeight * $pricePerKg - $supplierTotal;

        $settingDate = Setting::value('value') ?? now()->toDateString();

        // ---------- CREATE NEW SALE ----------
        $sale = Sale::create([
            'supplier_code' => $validated['supplier_code'],
            'customer_code' => strtoupper($validated['customer_code']),
            'customer_name' => $validated['customer_name'] ?? null,
            'item_code' => $validated['item_code'],
            'item_name' => $validated['item_name'],
            'weight' => $incomingNetWeight,
            'price_per_kg' => $pricePerKg,
            'pack_due' => $validated['pack_due'] ?? 0,
            'total' => $recalculatedIncomingTotal,
            'packs' => $numPacks,
            'CustomerPackCost' => $customerPackCost,
            'CustomerPackLabour' => $customerPackLabour,
            'SupplierWeight' => $incomingNetWeight,
            'SupplierPricePerKg' => $supplierPricePerKg,
            'SupplierTotal' => $supplierTotal,
            'SupplierPackCost' => $customerPackCost,
            'SupplierPackLabour' => $customerPackLabour,
            'profit' => $profit,
            'breakdown_history' => [$currentEntry],
            'Processed' => 'N',
            'CustomerBillEnteredOn' => now(),
            'UniqueCode' => auth()->user()->dataCode(),
            'Date' => $settingDate,
            'ip_address' => $ip,
            'given_amount' => $validated['given_amount'] ?? null,
            'bill_printed' => $billPrinted,
            'bill_no' => $validated['bill_no'] ?? null,
            'commission_amount' => $commissionAmount,
            'bag_real_weight' => $bagWeightPerUnit,
            'Kuliya' => $kuliya,
            'extra_pack_cost' => $extraPackCost,
        ]);

        return $sale->fresh();
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->saleLineRules());

        try {
            $sale = DB::transaction(fn () => $this->storeLine($validated, $request->filled('kuliya'), $request->ip()));

            return response()->json([
                'success' => true,
                'message' => 'New record created with updated total',
                'data' => $sale,
            ]);
        } catch (\Exception $e) {
            Log::error('Sales Entry Failed: ' . $e->getMessage());

            return response()->json([
                'error' => 'Failed: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Saves several sales lines in ONE request (the billing screen queues lines and sends them
     * together, so a bill costs one round trip instead of one per line).
     * Lines are saved in order with exactly the same rules as store(). Each line has a client_key:
     * a line whose key was already saved (a retry after a lost response) is not saved again.
     * Answers per line: {client_key, ok, sale} or {client_key, ok: false, error}.
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $request->validate([
            'lines' => 'required|array|min:1|max:100',
            'lines.*.client_key' => 'required|string|max:64',
        ]);

        $results = [];
        foreach ($request->input('lines') as $line) {
            $key = (string) ($line['client_key'] ?? '');
            $cacheKey = 'sale-line:' . auth()->id() . ':' . $key;
            try {
                $savedId = Cache::get($cacheKey);
                if ($savedId && ($already = Sale::find($savedId))) {
                    $results[] = ['client_key' => $key, 'ok' => true, 'sale' => $already];
                    continue;
                }

                $validator = \Illuminate\Support\Facades\Validator::make($line, $this->saleLineRules());
                if ($validator->fails()) {
                    $results[] = ['client_key' => $key, 'ok' => false, 'error' => $validator->errors()->first()];
                    continue;
                }
                $validated = $validator->validated();
                $hasKuliya = isset($line['kuliya']) && $line['kuliya'] !== '' && $line['kuliya'] !== null;

                $sale = DB::transaction(fn () => $this->storeLine($validated, $hasKuliya, $request->ip()));
                Cache::put($cacheKey, $sale->id, now()->addDay());
                $results[] = ['client_key' => $key, 'ok' => true, 'sale' => $sale];
            } catch (\Throwable $e) {
                Log::error('Bulk sales line failed: ' . $e->getMessage());
                $results[] = ['client_key' => $key, 'ok' => false, 'error' => 'Failed: ' . $e->getMessage()];
            }
        }

        return response()->json(['success' => true, 'results' => $results]);
    }
    public function markAllAsProcessed(Request $request)
    {
        try {
            DB::beginTransaction();

            Sale::where('Processed', 'N')->update([
                'Processed' => 'Y',
                'bill_printed' => DB::raw("IFNULL(bill_printed, 'N')") // Set to 'N' only if currently NULL
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'All sales with Processed = N are now marked as processed, and NULL bill_printed values set to N.'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            \Log::error('Error marking all sales as processed: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to mark sales as processed: ' . $e->getMessage()
            ], 500);
        }
    }

    public function markAsPrinted(Request $request)
    {

        $salesIds = $request->input('sales_ids');
        if (empty($salesIds)) {
            return response()->json(['status' => 'error', 'message' => 'No sales IDs provided.'], 400);
        }

        // defer_sms: the page prints first and then calls confirm-print (send SMS) or
        // cancel-print (put the bill back to unprinted). Without it: old behaviour.
        $deferSms = $request->boolean('defer_sms');

        try {

            // 1. ✅ HANDLE BILL NUMBER GENERATION
            $existingBillNo = Sale::whereIn('id', $salesIds)
                ->where('processed', 'Y')
                ->whereNotNull('bill_no')
                ->first()?->bill_no;

            $isNewBillNo = !$existingBillNo;
            $billNoToUse = $existingBillNo ?: $this->generateNewBillNumber();

            $salesRecords = null;
            $previousState = [];

            // 2. ✅ UPDATE SALES RECORDS IN TRANSACTION
            DB::transaction(function () use ($salesIds, $billNoToUse, &$salesRecords, &$previousState) {

                $salesRecords = Sale::whereIn('id', $salesIds)->get();

                foreach ($salesRecords as $sale) {

                    // Remember the state before printing so a cancelled print can be undone
                    $previousState[] = [
                        'id' => $sale->id,
                        'bill_printed' => $sale->bill_printed,
                        // The column is "Processed"; read it whichever way the attribute is keyed
                        'processed' => $sale->getAttribute('Processed') ?? $sale->getAttribute('processed'),
                        'bill_no' => $sale->bill_no,
                        'FirstTimeBillPrintedOn' => $sale->FirstTimeBillPrintedOn,
                        // The column is "BillReprintAfterchanges" (lower-case c)
                        'BillReprintAfterChanges' => $sale->getAttribute('BillReprintAfterchanges') ?? $sale->getAttribute('BillReprintAfterChanges'),
                    ];

                    if ($sale->bill_printed === 'Y') {
                        $sale->BillReprintAfterChanges = now();
                    }

                    $sale->bill_printed = 'Y';
                    $sale->processed = 'Y';
                    $sale->bill_no = $billNoToUse;
                    $sale->FirstTimeBillPrintedOn = $sale->FirstTimeBillPrintedOn ?? now();
                    $sale->save();
                }
            });

            // ✅ FIX: Prepare sales data from actual database records, NOT from request
            $formattedSalesData = [];
            foreach ($salesRecords as $sale) {
                $formattedSalesData[] = [
                    'id' => $sale->id,
                    'item_name' => $sale->item_name,
                    'item_code' => $sale->item_code,
                    'weight' => (float) $sale->weight,
                    'price_per_kg' => (float) $sale->price_per_kg,
                    'packs' => (int) $sale->packs,
                    'supplier_code' => $sale->supplier_code,
                    'customer_code' => $sale->customer_code,
                    'total' => (float) $sale->total,
                    'SupplierTotal' => (float) $sale->SupplierTotal,
                    'SupplierPricePerKg' => (float) $sale->SupplierPricePerKg,
                    'CustomerPackCost' => (float) ($sale->CustomerPackCost ?? 0),
                    'Kuliya' => (float) ($sale->Kuliya ?? 0),
                    'commission_amount' => (float) ($sale->commission_amount ?? 0),
                ];
            }

            // 3. ✅ CREATE PUBLIC BILL LINK WITH ACTUAL SALES DATA
            $token = Str::random(40);
            $baseUrl = env('APP_FRONTEND_URL', 'https://goviraju.lk/DBS_30500/');
            $publicUrl = rtrim($baseUrl, '/') . "/view-bill/" . $token;

            DB::table('bill_links')->insert([
                'token' => $token,
                'bill_no' => $billNoToUse,
                'sales_data' => json_encode($formattedSalesData), // ✅ FIXED: Using actual data from DB
                'loan_amount' => $request->loan_amount ?? 0,
                'customer_name' => $request->customer_name,
                'created_at' => now(),
                'updated_at' => now()
            ]);

            // 4. ✅ RESOLVE TELEPHONE NUMBER
            $customerCode = $request->customer_code
                ?? $request->customer_name
                ?? ($salesRecords->first()->customer_code ?? null);

            $smsContext = [
                'sales_ids' => $salesIds,
                'bill_no' => $billNoToUse,
                'public_url' => $publicUrl,
                'telephone_no' => $request->telephone_no,
                'customer_code' => $customerCode,
            ];

            if ($deferSms) {
                // Kept for 1 hour: enough for the print dialog + the "did it print?" answer
                Cache::put("sales-print:{$token}", [
                    'previous' => $previousState,
                    'bill_no' => $billNoToUse,
                    'is_new_bill_no' => $isNewBillNo,
                    'sms' => $smsContext,
                ], now()->addHour());

                return response()->json([
                    'status' => 'success',
                    'message' => 'Sales marked as printed; waiting for print confirmation.',
                    'bill_no' => $billNoToUse,
                    'bill_link' => $publicUrl,
                    'print_token' => $token,
                ]);
            }

            // 5. ✅ SEND SMS VIA TEXT.LK (after the response, so printing never waits for it)
            app()->terminating(fn () => $this->sendCustomerBillSms($smsContext));

            return response()->json([
                'status' => 'success',
                'message' => 'Sales processed and SMS sent via Text.lk!',
                'bill_no' => $billNoToUse,
                'bill_link' => $publicUrl
            ]);

        } catch (\Exception $e) {

            Log::error('markAsPrinted Failed:', ['error' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update records.'
            ], 500);
        }
    }

    /**
     * The bill printed (user answered "yes" after the print dialog): send the SMS.
     */
    public function confirmPrint(Request $request)
    {
        $request->validate(['print_token' => 'required|string']);

        $pending = Cache::pull("sales-print:{$request->print_token}");
        if (!$pending) {
            return response()->json(['status' => 'error', 'message' => 'Print request not found or expired.'], 404);
        }

        $sms = $pending['sms'];
        app()->terminating(fn () => $this->sendCustomerBillSms($sms));

        return response()->json(['status' => 'success', 'bill_no' => $pending['bill_no']]);
    }

    /**
     * The bill did not print (user answered "no"): put the records back in the
     * unprinted section, remove the bill link, and free the bill number if possible.
     * Bills that were already printed before (reprints) keep their printed state.
     */
    public function cancelPrint(Request $request)
    {
        $request->validate(['print_token' => 'required|string']);

        $pending = Cache::get("sales-print:{$request->print_token}");
        if (!$pending) {
            return response()->json(['status' => 'error', 'message' => 'Print request not found or expired.'], 404);
        }

        DB::transaction(function () use ($pending, $request) {
            foreach ($pending['previous'] as $prev) {
                $sale = Sale::find($prev['id']);
                if (!$sale) {
                    continue;
                }

                $wasPrinted = $prev['bill_printed'] === 'Y';
                $sale->bill_printed = $wasPrinted ? 'Y' : 'N'; // new or unprinted -> unprinted section
                $sale->processed = $wasPrinted ? ($prev['processed'] ?? 'Y') : 'Y';
                $sale->bill_no = $prev['bill_no'];
                $sale->FirstTimeBillPrintedOn = $prev['FirstTimeBillPrintedOn'];
                $sale->BillReprintAfterChanges = $prev['BillReprintAfterChanges'];
                $sale->save();
            }

            DB::table('bill_links')->where('token', $request->print_token)->delete();

            // Give the bill number back if nothing has used a later number since
            if ($pending['is_new_bill_no']) {
                $counter = \App\Models\BillNumber::lockForUpdate()->first();
                if ($counter && (string) $counter->last_bill_no === (string) $pending['bill_no']) {
                    $counter->last_bill_no -= 1;
                    $counter->save();
                }
            }
        });

        Cache::forget("sales-print:{$request->print_token}");

        return response()->json(['status' => 'success', 'message' => 'Bill moved back to unprinted.']);
    }

    /**
     * Customer bill SMS (Text.lk) with item summary, bill total and public bill link.
     */
    private function sendCustomerBillSms(array $context): void
    {
        $salesIds = $context['sales_ids'];
        $billNoToUse = $context['bill_no'];
        $publicUrl = $context['public_url'];
        $customerCode = $context['customer_code'];

        // ✅ RESOLVE TELEPHONE NUMBER
        $to = $context['telephone_no'];

        if (empty($to) && !empty($customerCode)) {

            $customer = Customer::where('short_name', $customerCode)->first();

            if ($customer) {
                $to = $customer->telephone_no;
            }
        }

        if (empty($to)) {
            return;
        }

        if (empty(env('TEXTLK_API_KEY'))) {
            Log::warning("Text.lk API key not set in .env, customer bill SMS not sent", ['bill_no' => $billNoToUse]);
            return;
        }

        // ✅ GENERATE ITEM SUMMARY + BILL FINAL TOTAL
        $itemsForSummary = Sale::whereIn('id', $salesIds)->get();

        // ✅ Bill Final Total (total + CustomerPackCost)
        $billFinalTotal = $itemsForSummary->sum(function ($item) {
            return (float) $item->total + (float) $item->CustomerPackCost;
        });

        // ✅ Group summary
        $summaryString = $itemsForSummary->groupBy('item_code')->map(function ($group) {

            $itemName = $group->first()->item_name;
            $itemCode = $group->first()->item_code;
            $totalWeight = $group->sum('weight');
            $totalPacks = $group->sum('packs');

            return "{$itemName}({$itemCode})={$totalWeight}/{$totalPacks}";
        })->implode("\n");

        // ✅ SEND SMS VIA TEXT.LK
        try {

            // ✅ Clean number: remove +, spaces, dashes
            $to = preg_replace('/[^0-9]/', '', $to);

            // ✅ Convert 07XXXXXXXX -> 947XXXXXXXX
            if (str_starts_with($to, '0')) {
                $to = '94' . substr($to, 1);
            }

            // ✅ UPDATED MESSAGE BODY WITH BILL FINAL TOTAL
            $messageBody =
                "Customer Bill,\n" .
                "Hello {$customerCode},\n" .
                "Bill #{$billNoToUse} Summary:\n" .
                "{$summaryString}\n" .
                "Bill Final Total: " . number_format($billFinalTotal, 2) . "\n" .
                "View: {$publicUrl}";

            $textLKSMS = new TextLKSMSMessage();

            $result = $textLKSMS->recipient($to)
                ->message($messageBody)
                ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                ->apiKey(env('TEXTLK_API_KEY'))
                ->send();

            if ($result) {
                Log::info("Text.lk SMS sent successfully to: " . $to);
            } else {
                Log::error("Text.lk SMS failed to send to: " . $to);
            }

        } catch (\Exception $e) {

            Log::error("=== TEXT.LK SMS SENDING FAILED ===");
            Log::error("Target Number: " . $to);
            Log::error("Error Message: " . $e->getMessage());
            Log::error("=================================");
        }
    }

    /**
     * The number the next new customer bill will get, for the print preview.
     * Read-only: the number is only used up by markAsPrinted.
     */
    /**
     * Email a copy of a printed customer bill (F1) or supplier bill (F4, kind=supplier).
     * Answers at once; the email is sent after the response has gone back, so the
     * billing screen never waits for the mail server. Failures are only logged.
     */
    public function emailBillCopy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bill_no' => 'required|string|max:50',
            'customer_code' => 'nullable|string|max:100',
            'customer_name' => 'nullable|string|max:255',
            'total' => 'nullable|numeric',
            'html' => 'required|string|max:2000000',
            'kind' => 'nullable|in:customer,supplier',
        ]);

        $recipients = array_values(array_filter(array_map('trim', explode(',', (string) config('services.bill_copy.to')))));
        if (empty($recipients)) {
            return response()->json(['status' => 'skipped']);
        }

        $mail = new CustomerBillMail(
            billNo: $data['bill_no'],
            customerCode: strtoupper((string) ($data['customer_code'] ?? '')),
            customerName: (string) ($data['customer_name'] ?? ''),
            billTotal: (float) ($data['total'] ?? 0),
            billHtml: $data['html'],
            printedAt: now()->format('Y-m-d h:i A'),
            kind: $data['kind'] ?? 'customer',
        );

        dispatch(function () use ($recipients, $mail, $data) {
            try {
                Mail::to($recipients)->send($mail);
            } catch (\Throwable $e) {
                Log::warning("Customer bill email failed for bill {$data['bill_no']}: " . $e->getMessage());
            }
        })->afterResponse();

        return response()->json(['status' => 'queued']);
    }

    public function nextBillNumber()
    {
        $lastBillNo = \App\Models\BillNumber::first()?->last_bill_no ?? 999;

        return response()->json(['next_bill_no' => (int) $lastBillNo + 1]);
    }

    private function generateNewBillNumber()
    {
        return \DB::transaction(function () {
            $bill = \App\Models\BillNumber::lockForUpdate()->first();
            if (!$bill) {
                $bill = \App\Models\BillNumber::create(['last_bill_no' => 999]);
            }
            $bill->last_bill_no += 1;
            $bill->save();
            return $bill->last_bill_no;
        });
    }

    public function update(Request $request, Sale $sale)
    {
        // --- 1. Validation ---
        $validatedData = $request->validate([
            'customer_code' => 'required|string|max:255',
            'customer_name' => 'nullable|string|max:255',
            'supplier_code' => 'nullable|string|max:255',
            'item_code' => 'required|string|max:255',
            'item_name' => 'required|string|max:255',
            'weight' => 'required|numeric|min:0',
            'price_per_kg' => 'required|numeric|min:0',
            'pack_due' => 'nullable|numeric|min:0',
            'total' => 'required|numeric|min:0',
            'packs' => 'required|integer|min:0',
            'given_amount' => 'nullable|numeric|min:0',
            'bill_no' => 'nullable|string|max:255',
            'bill_printed' => 'nullable|string|in:N,Y',
            'update_related_price' => 'nullable|boolean',
            'less_one_kg' => 'nullable|boolean',
            'kuliya' => 'nullable|numeric',  // ← ADD THIS LINE
        ]);

        DB::beginTransaction();
        $affectedSales = [];

        // ⭐ Capture original data BEFORE any updates
        $originalData = $sale->toArray();

        try {
            $settingDate = Setting::value('value');
            $formattedDate = \Carbon\Carbon::parse($settingDate)->format('Y-m-d');

            $newPricePerKg = $validatedData['price_per_kg'];
            $commissionAmount = 0.00;

            // --- 2. Fetch Fresh Item Data ---
            $item = Item::where('no', $validatedData['item_code'])->first();
            if (!$item) {
                throw new \Exception('Item not found for calculation.');
            }

            // The tick's extra pack cost stays with the line; the weight sent here is already the final one
            $itemPackCost = (float) ($item->pack_cost ?? 0);
            $extraPackCost = isset($validatedData['less_one_kg'])
                ? ($validatedData['less_one_kg'] ? Sale::TICK_PACK_COST : 0)
                : (int) $sale->extra_pack_cost;
            $newBagPrice = $itemPackCost + $extraPackCost;

            // --- 3. Commission Rule Logic ---
            $commissionAmount = $this->findCommissionAmount(
                $validatedData['item_code'],
                $validatedData['supplier_code'] ?? $sale->supplier_code,
                $newPricePerKg
            );

            // --- 4. Main Record Calculations ---
            $supplierPricePerKg = abs($newPricePerKg - $commissionAmount);
            $newSupplierTotal = $validatedData['weight'] * $supplierPricePerKg;
            $newTotal = ($validatedData['weight'] * $newPricePerKg) + ($validatedData['packs'] * $newBagPrice);
            // Commission earned only: the bag charge in $newTotal is not profit
            $newProfit = ($validatedData['weight'] * $newPricePerKg) - $newSupplierTotal;

            // --- KULIYA CALCULATION ---
            $bagWeightPerUnit = (float) ($item->bag_real_price ?? 0);
            $totalBagWeight = $bagWeightPerUnit * $validatedData['packs'];
            $incomingNetWeight = $validatedData['weight'] - $totalBagWeight;

            $kuliya = $request->filled('kuliya')
                ? (float) $validatedData['kuliya']
                : $this->calculateKuliya($validatedData['item_code'], $validatedData['item_name'], $incomingNetWeight, (int) $validatedData['packs']);

            // --- 5. Track Original for Adjustment Logs ---
            // Customer bill printed: every save is logged (as before).
            // Only the supplier bill printed: logged when anything changed, even just the kuliya.
            $customerBillPrinted = ($originalData['bill_printed'] ?? null) === 'Y';
            $supplierBillPrinted = ($originalData['supplier_bill_printed'] ?? null) === 'Y';
            $supplierBillNo = $supplierBillPrinted ? ($originalData['supplier_bill_no'] ?: 'Y') : null;
            $originalAdjustment = [
                'customer_code' => $originalData['customer_code'],
                'supplier_code' => $originalData['supplier_code'] ?? null,
                'code' => $originalData['item_code'],
                'item_code' => $originalData['item_code'],
                'item_name' => $originalData['item_name'],
                'weight' => $originalData['weight'],
                'price_per_kg' => $originalData['price_per_kg'],
                'total' => $originalData['total'],
                'packs' => $originalData['packs'],
                'kuliya' => $originalData['Kuliya'] ?? null,
                'bill_no' => $originalData['bill_no'],
                'supplier_bill_no' => $supplierBillNo,
                'type' => 'original',
                'original_created_at' => \Carbon\Carbon::parse($sale->Date)
                    ->setTimeFrom(\Carbon\Carbon::parse($sale->created_at))
                    ->format('Y-m-d H:i:s'),
                'Date' => $formattedDate,
            ];
            if ($customerBillPrinted) {
                Salesadjustment::create($originalAdjustment);
            }

            // --- 6. Update Main Sale Record ---
            $sale->update([
                'customer_code' => $validatedData['customer_code'],
                'customer_name' => $validatedData['customer_name'] ?? $sale->customer_name,
                'code' => $validatedData['item_code'],
                'supplier_code' => $validatedData['supplier_code'] ?? $sale->supplier_code,
                'item_code' => $validatedData['item_code'],
                'item_name' => $validatedData['item_name'],
                'weight' => $validatedData['weight'],
                'packs' => $validatedData['packs'],
                'price_per_kg' => $newPricePerKg,
                'commission_amount' => $commissionAmount,
                'SupplierPricePerKg' => $supplierPricePerKg,
                'SupplierTotal' => $newSupplierTotal,
                'pack_due' => $newBagPrice,
                'CustomerPackLabour' => $newBagPrice,
                'CustomerPackCost' => $newBagPrice,
                'SupplierPackCost' => $extraPackCost === (int) $sale->extra_pack_cost ? $sale->SupplierPackCost : $newBagPrice,
                'extra_pack_cost' => $extraPackCost,
                'total' => $newTotal,
                'profit' => $newProfit,
                'given_amount' => $validatedData['given_amount'] ?? $sale->given_amount,
                'bill_no' => $validatedData['bill_no'] ?? $sale->bill_no,
                'bill_printed' => $validatedData['bill_printed'] ?? $sale->bill_printed,
                'Kuliya' => $kuliya,  // ← ADD THIS LINE
                'updated' => 'Y',
                'BillChangedOn' => now(),
            ]);

            // --- 7. Bulk Update Logic ---
            if ($request->input('update_related_price') === true) {
                $customerCode = $validatedData['customer_code'];
                $itemCode = $validatedData['item_code'];
                $supplierCode = $validatedData['supplier_code'] ?? $sale->supplier_code;

                $updateQuery = Sale::where('customer_code', $customerCode)
                    ->where('item_code', $itemCode)
                    ->where('supplier_code', $supplierCode)
                    ->where('id', '!=', $sale->id);

                if ($sale->bill_printed === 'Y' && $sale->bill_no) {
                    $updateQuery->where('bill_printed', 'Y')->where('bill_no', $sale->bill_no);
                } else {
                    $updateQuery->where(function ($query) {
                        $query->where('bill_printed', 'N')->orWhereNull('bill_printed');
                    });
                }

                $updateQuery->update([
                    'item_code' => $itemCode,
                    'item_name' => $validatedData['item_name'],
                    'price_per_kg' => $newPricePerKg,
                    'commission_amount' => $commissionAmount,
                    'SupplierPricePerKg' => $supplierPricePerKg,
                    // each line keeps its own extra pack cost
                    'pack_due' => DB::raw("$itemPackCost + extra_pack_cost"),
                    'CustomerPackLabour' => DB::raw("$itemPackCost + extra_pack_cost"),
                    'CustomerPackCost' => DB::raw("$itemPackCost + extra_pack_cost"),
                    'Kuliya' => $kuliya,  // ← ADD THIS LINE
                    'total' => DB::raw("weight * $newPricePerKg + packs * ($itemPackCost + extra_pack_cost)"),
                    'SupplierTotal' => DB::raw("weight * $supplierPricePerKg"),
                    'profit' => DB::raw("(weight * $newPricePerKg) - (weight * $supplierPricePerKg)"),
                    'updated' => 'Y',
                ]);

                $affectedSales = Sale::where('customer_code', $customerCode)
                    ->where('item_code', $itemCode)
                    ->where('supplier_code', $supplierCode);

                if ($sale->bill_printed === 'Y' && $sale->bill_no) {
                    $affectedSales->where('bill_printed', 'Y')->where('bill_no', $sale->bill_no);
                } else {
                    $affectedSales->where(function ($query) {
                        $query->where('bill_printed', 'N')->orWhereNull('bill_printed');
                    });
                }
                $affectedSales = $affectedSales->get();
            } else {
                $affectedSales = collect([$sale->fresh()]);
            }

            // --- 8. Finalize Adjustments & Stock ---
            foreach (array_unique(array_filter([$originalData['code'] ?? null, $sale->fresh()->code ?? null])) as $grnCode) {
                $this->updateGrnRemainingStock($grnCode);
            }

            if ($customerBillPrinted || $supplierBillPrinted) {
                $newData = $sale->fresh();
                $updatedAdjustment = [
                    'customer_code' => $newData['customer_code'],
                    'supplier_code' => $newData['supplier_code'] ?? null,
                    'code' => $newData['item_code'],
                    'item_code' => $newData['item_code'],
                    'item_name' => $newData['item_name'],
                    'weight' => $newData['weight'],
                    'price_per_kg' => $newData['price_per_kg'],
                    'total' => $newData['total'],
                    'packs' => $newData['packs'],
                    'kuliya' => $newData['Kuliya'] ?? null,
                    'bill_no' => $newData['bill_no'],
                    'supplier_bill_no' => $supplierBillNo,
                    'type' => 'updated',
                    'original_created_at' => $originalAdjustment['original_created_at'],
                    'Date' => $formattedDate,
                ];

                $changed = false;
                foreach (['customer_code', 'supplier_code', 'item_code', 'bill_no'] as $f) {
                    if (trim((string) $originalAdjustment[$f]) !== trim((string) $updatedAdjustment[$f])) $changed = true;
                }
                foreach (['weight', 'price_per_kg', 'packs', 'total', 'kuliya'] as $f) {
                    if (abs((float) $originalAdjustment[$f] - (float) $updatedAdjustment[$f]) >= 0.005) $changed = true;
                }

                if ($customerBillPrinted) {
                    Salesadjustment::create($updatedAdjustment);
                } elseif ($changed) {
                    Salesadjustment::create($originalAdjustment);
                    Salesadjustment::create($updatedAdjustment);
                }
            }

            DB::commit();

            // --- 9a. WhatsApp to the owner when a PRINTED bill was changed (sent after the response) ---
            $waClick = null;
            if ($customerBillPrinted) {
                try {
                    $wa = app(\App\Services\WhatsAppService::class);
                    $waText = $wa->billChangedMessage($originalData, $sale->fresh()->toArray());
                    $waClick = $wa->clickToChat($waText);
                    $wa->notifyLater('bill_changed', $waText);
                } catch (\Throwable $waEx) {
                    Log::error('WhatsApp (bill changed) failed: ' . $waEx->getMessage());
                }
            }

            // --- 9. SEND DETAILED UPDATE NOTIFICATION SMS ---
            try {
                $adminPhone = '94702758908';
                $now = now()->format('Y-m-d H:i');

                // Generate detailed Old vs New rows
                $oldRow = "OLD: {$originalData['item_code']}, Wt:{$originalData['weight']}, Pk:{$originalData['packs']}, Pr:{$originalData['price_per_kg']}, Kuliya:{$originalData['Kuliya']}, Tot:{$originalData['total']}";
                $newRow = "NEW: {$sale->item_code}, Wt:{$sale->weight}, Pk:{$sale->packs}, Pr:{$sale->price_per_kg}, Kuliya:{$sale->Kuliya}, Tot:{$sale->total}";

                $messageBody = "⚠️ SALE UPDATED\n" .
                    "Time: {$now}\n" .
                    "Cust: {$sale->customer_code}\n" .
                    "{$oldRow}\n" .
                    "{$newRow}\n" .
                    "Bill: " . ($sale->bill_no ?? 'N/A');

                // Using your existing library
                // Sent after the response so the cashier never waits for the SMS gateway
                app()->terminating(function () use ($adminPhone, $messageBody) {
                    try {
                        (new \TextLK\SMS\TextLKSMSMessage())
                            ->recipient($adminPhone)
                        ->message($messageBody)
                        ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                        ->apiKey(env('TEXTLK_API_KEY'))
                        ->send();
                    } catch (\Throwable $smsEx) {
                        Log::error('Admin SMS failed: ' . $smsEx->getMessage());
                    }
                });

                Log::info("Detailed update SMS queued for Sale ID: " . $sale->id);

            } catch (\Exception $smsEx) {
                Log::error("Update SMS Failed: " . $smsEx->getMessage());
            }

            return response()->json(['success' => true, 'sales' => $affectedSales->toArray(), 'whatsapp' => $waClick]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update sales record: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
    /**
     * Commission per kg for a sale, from the commission rules (see Commission::amountFor).
     */
    private function findCommissionAmount($itemCode, $supplierCode, $pricePerKg): float
    {
        return Commission::amountFor($itemCode, $supplierCode, $pricePerKg);
    }

/**
 * Default kuliya for a record ($weight is the record's net weight):
 *   item has a kuliya per bag (items.pack_due, "මල්ලක කුලිය") -> pack_due × packs
 *   item has none -> under 50 kg = the weight, 50 kg or more = 50
 * Used only when the request doesn't send its own kuliya; a kuliya typed in the sales
 * screen is saved as given. Must match calculateKuliyaLocally() in the frontend's SalesEntry.jsx.
 */
private function calculateKuliya($itemCode, $itemName, $weight, $packs = 0)
{
    $perBag = (float) (Item::where('no', $itemCode)->value('pack_due') ?? 0);
    if ($perBag > 0) {
        return round($perBag * max((int) $packs, 1), 2);
    }

    $weight = (float) $weight;

    if ($weight <= 0) {
        return 0;
    }

    if ($weight >= 50) {
        return 50;
    }

    return round($weight, 2);
}
    public function calculateKuliyaApi(Request $request)
    {
        $request->validate([
            'item_code' => 'required|string',
            'item_name' => 'required|string',
            'weight' => 'required|numeric',
            'packs' => 'required|numeric',
            'bag_real_weight' => 'nullable|numeric',
        ]);

        $bagWeightPerUnit = (float) ($request->bag_real_weight ?? 0);
        $numPacks = (int) $request->packs;
        $totalBagWeight = $bagWeightPerUnit * $numPacks;
        $incomingNetWeight = (float) $request->weight - $totalBagWeight;

        $kuliya = $this->calculateKuliya(
            $request->item_code,
            $request->item_name,
            $incomingNetWeight,
            $numPacks
        );

        return response()->json(['kuliya' => $kuliya]);
    }
    public function destroy(Sale $sale)
    {
        try {
            // 1. Get setting date safely
            $settingDate = Setting::value('value') ?? now();
            $formattedDate = Carbon::parse($settingDate)->format('Y-m-d');

            // Log (and SMS) the deletion when the customer bill OR the supplier bill was printed
            $customerBillPrinted = $sale->bill_printed === 'Y';
            $supplierBillPrinted = $sale->supplier_bill_printed === 'Y';
            if ($customerBillPrinted || $supplierBillPrinted) {

                // --- A. Log to Salesadjustment Table ---
                $adjustmentData = [
                    'customer_code' => $sale->customer_code,
                    'supplier_code' => $sale->supplier_code,
                    'code' => $sale->item_code,
                    'item_code' => $sale->item_code,
                    'item_name' => $sale->item_name,
                    'weight' => $sale->weight,
                    'price_per_kg' => $sale->price_per_kg,
                    'total' => $sale->total,
                    'packs' => $sale->packs,
                    'bill_no' => $sale->bill_no,
                    'original_created_at' => $sale->created_at,
                    'Date' => $formattedDate,
                    'supplier_bill_no' => $supplierBillPrinted ? ($sale->supplier_bill_no ?: 'Y') : null,
                    'kuliya' => $sale->Kuliya,
                ];

                Salesadjustment::create($adjustmentData + ['type' => 'original']);
                Salesadjustment::create($adjustmentData + ['type' => 'deleted']);

                // --- WhatsApp to the owner when a line of a PRINTED bill is deleted (sent after the response) ---
                if ($customerBillPrinted) {
                    try {
                        $wa = app(\App\Services\WhatsAppService::class);
                        $waText = $wa->billDeletedMessage($sale->toArray());
                        $waClick = $wa->clickToChat($waText);
                        $wa->notifyLater('bill_deleted', $waText);
                    } catch (\Throwable $waEx) {
                        Log::error('WhatsApp (bill deleted) failed: ' . $waEx->getMessage());
                    }
                }

                // --- B. Send Deleted Notification SMS ---
                try {
                    $adminPhone = '94702758908';
                    $now = now()->format('Y-m-d H:i');

                    $messageBody = ($customerBillPrinted ? "❌ PRINTED SALE DELETED\n" : "❌ SALE DELETED (SUPPLIER BILL PRINTED)\n") .
                        ($supplierBillPrinted ? "Supplier: {$sale->supplier_code}, Supplier bill: " . ($sale->supplier_bill_no ?: 'N/A') . "\n" : '') .
                        "Time: {$now}\n" .
                        "Bill: " . ($sale->bill_no ?? 'N/A') . "\n" .
                        "Cust: {$sale->customer_code}\n" .
                        "Item: {$sale->item_code}\n" .
                        "Wt: {$sale->weight}, Pk: {$sale->packs}\n" .
                        "Price: {$sale->price_per_kg}, Tot: {$sale->total}";

                    // Sent after the response so the cashier never waits for the SMS gateway
                    app()->terminating(function () use ($adminPhone, $messageBody) {
                        try {
                            (new \TextLK\SMS\TextLKSMSMessage())
                                ->recipient($adminPhone)
                            ->message($messageBody)
                            ->senderId(env('TEXTLK_SENDER_ID', 'TextLKDemo'))
                            ->apiKey(env('TEXTLK_API_KEY'))
                            ->send();
                        } catch (\Throwable $smsEx) {
                            Log::error('Admin SMS failed: ' . $smsEx->getMessage());
                        }
                    });

                    Log::info("Deletion SMS queued for Printed Sale ID: " . $sale->id);

                } catch (\Exception $smsEx) {
                    // We catch SMS errors separately so the DB deletion still happens
                    Log::error("Deletion SMS Failed: " . $smsEx->getMessage());
                }
            }

            // 2. Perform actual deletion and update stock
            $saleCode = $sale->code;
            $sale->delete();
            $this->updateGrnRemainingStock($saleCode);

            return response()->json([
                'success' => true,
                'message' => 'Sales record deleted successfully.',
                'whatsapp' => $waClick ?? null,
            ]);

        } catch (\Exception $e) {
            Log::error('Error deleting sale', [
                'sale_id' => $sale->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'An error occurred while deleting the sale.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Recalculates the remaining packs/weight of GRN stock with SQL sums.
     * With a code: only that GRN code (what a sale edit/delete touches). Without: every code.
     * (The old version loaded every GRN row, every sale and the whole sales history into
     * memory on each call, which got slower every day as the history grew.)
     */
    public function updateGrnRemainingStock(?string $code = null): void
    {
        $codes = ($code !== null && $code !== '')
            ? [$code]
            : GrnEntry::select('code')->distinct()->pluck('code')->all();

        foreach ($codes as $grnCode) {
            if ($grnCode === null || $grnCode === '') {
                continue;
            }

            $grn = GrnEntry::where('code', $grnCode)
                ->selectRaw('COUNT(*) as n,
                    COALESCE(SUM(original_packs), 0) as op, COALESCE(SUM(original_weight), 0) as ow,
                    COALESCE(SUM(wasted_packs), 0) as wp, COALESCE(SUM(wasted_weight), 0) as ww')
                ->first();
            if (!$grn || (int) $grn->n === 0) {
                continue;
            }

            $sold = Sale::where('code', $grnCode)
                ->selectRaw('COALESCE(SUM(packs), 0) as p, COALESCE(SUM(weight), 0) as w')->first();
            $soldHistory = SalesHistory::where('code', $grnCode)
                ->selectRaw('COALESCE(SUM(packs), 0) as p, COALESCE(SUM(weight), 0) as w')->first();

            $remainingPacks = (float) $grn->op - (float) $sold->p - (float) $soldHistory->p - (float) $grn->wp;
            $remainingWeight = (float) $grn->ow - (float) $sold->w - (float) $soldHistory->w - (float) $grn->ww;

            GrnEntry::where('code', $grnCode)->update([
                'packs' => max($remainingPacks, 0),
                'weight' => max($remainingWeight, 0),
            ]);
        }
    }


    public function saveAsUnprinted(Request $request)
    {

        $validated = $request->validate([
            'sale_ids' => 'required|array',
            'sale_ids.*' => 'integer|exists:sales,id', // Check that each ID exists
        ]);

        if (!empty($validated['sale_ids'])) {
            Sale::whereIn('id', $validated['sale_ids'])->update(['is_printed' => 0]);
        }

        return response()->json(['success' => true]);
    }

    public function getUnprintedSales($customer_code)
    {
        $sales = Sale::where('customer_code', $customer_code)
            ->where('bill_printed', 'N')
            ->get();

        // Return the sales records as a JSON response
        return response()->json($sales);
    }
    public function getAllSalesData()
    {
        try {
            // Fetch all sales records from the database
            $allSales = Sale::all();

            // Return the sales records as a JSON response
            return response()->json($allSales);

        } catch (\Exception $e) {
            // Log the full error for server-side debugging
            Log::error('Failed to retrieve sales data: ' . $e->getMessage(), [
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'exception_trace' => $e->getTraceAsString(),
            ]);

            // Return a detailed error response to the client
            return response()->json([
                'error' => 'Failed to retrieve sales data.',
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], 500);
        }
    }
    public function getAllSales()
    {
        $sales = Sale::all(); // or your logic
        return response()->json(['sales' => $sales]);
    }

    public function getLoanAmount(Request $request)
    {
        // Validate the request to ensure a customer_short_name is present.
        $request->validate(['customer_short_name' => 'required|string']);

        $customerShortName = $request->input('customer_short_name');

        // Sum of 'old' loan_type amounts
        $oldSum = CustomersLoan::where('customer_short_name', $customerShortName)
            ->where('loan_type', 'old')
            ->sum('amount');

        // Sum of 'today' loan_type amounts
        $todaySum = CustomersLoan::where('customer_short_name', $customerShortName)
            ->where('loan_type', 'today')
            ->sum('amount');

        // Calculate total loan amount based on your logic
        if ($todaySum == 0) {
            $totalLoanAmount = $oldSum;
        } else {
            $totalLoanAmount = $todaySum - $oldSum;
        }

        // Return the sum as a JSON response.
        return response()->json(['total_loan_amount' => $totalLoanAmount]);
    }


    public function updateGivenAmount(Request $request, Sale $sale)
    {
        $validated = $request->validate([
            'given_amount' => 'required|numeric|min:0',
            // Validate that credit_transaction is either Y or N
            'credit_transaction' => 'sometimes|string|in:Y,N',
        ]);

        // 🔹 Update the sale with both the amount and the credit flag
        $sale->update([
            'given_amount' => $validated['given_amount'] ?? null,
            // Fallback to 'N' if the frontend doesn't send it for some reason
            'credit_transaction' => $request->get('credit_transaction', 'N'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Given amount and credit status updated successfully',
            'sale' => $sale->fresh() // .fresh() ensures you return the latest DB state
        ]);
    }
    public function processDay(Request $request)
    {
        $recipientEmails = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('services.day_end_report.to'))
        )));

        // ✅ Use selected date from frontend
        $processLogDate = $request->input('date') ?? now()->toDateString();

        // ✅ Get last stored date from settings.value (ONLY for adjustments)
        $lastSetting = Setting::where('key', 'last_day_started_date')->first();
        $adjustmentDate = $lastSetting ? $lastSetting->value : $processLogDate;

        // 1️⃣ Fetch Current Sales - every record is moved
        $allSales = Sale::all();
        $movedSaleIds = $allSales->pluck('id')->all();
        $totalRecordsToMove = $allSales->count();

        if ($totalRecordsToMove === 0) {
            return response()->json([
                'success' => false,
                'message' => "Sales table is empty."
            ], 404);
        }

        // 2️⃣ Fetch Adjustments using PREVIOUS stored date
        $adjustments = Salesadjustment::whereDate('Date', $adjustmentDate)
            ->orderBy('created_at', 'desc')
            ->get();

        // advance_created_date is a text column that can hold non-date values,
        // so match the date prefix instead of DATE() which errors in strict mode
        Supplier::where('advance_created_date', 'like', $processLogDate . '%')
            ->update([
                'advance_amount' => 0,
                'advance_created_date' => null
            ]);

        // 3️⃣ Summarize Sales by item
        $summarizedSales = Sale::selectRaw("
            item_code, item_name,
            SUM(packs) AS packs,
            SUM(weight) AS weight,
            SUM(total) AS total
        ")
            ->whereIn('id', $movedSaleIds)
            ->groupBy('item_code', 'item_name')
            ->orderBy('item_name', 'asc')
            ->get();

        // Add pack cost (item pack_due)
        $packDues = Item::whereIn('no', $summarizedSales->pluck('item_code'))->pluck('pack_due', 'no');
        $summarizedSales = $summarizedSales->map(function ($sale) use ($packDues) {
            $sale->pack_cost = (float) ($packDues[$sale->item_code] ?? 0);
            return $sale;
        });

        // 4️⃣ Group Sales by Customer → Bill
        $groupedSales = $allSales->sortBy('bill_no')->groupBy('customer_code')->sortKeys()->map(function ($customerSales) {
            return $customerSales->groupBy('bill_no');
        });

        // 5️⃣ Supplier Report
        $supplierReport = $allSales->sortByDesc('Date')->groupBy('supplier_code')->sortKeys();

        // Totals
        $totals = $summarizedSales->reduce(function ($acc, $sale) {
            $acc['total_weight'] += (float) $sale->weight;
            $acc['total_packs'] += (float) $sale->packs;
            $acc['total_pack_cost'] += (float) $sale->packs * (float) $sale->pack_cost;
            $acc['total_sales'] += (float) $sale->total;
            $acc['total_net_total'] += ((float) $sale->total - ((float) $sale->packs * (float) $sale->pack_cost));
            return $acc;
        }, [
            'total_weight' => 0.0,
            'total_packs' => 0.0,
            'total_pack_cost' => 0.0,
            'total_sales' => 0.0,
            'total_net_total' => 0.0
        ]);

        // 6️⃣ How the day went: today vs previous days in history (must run before the move)
        $summary = \App\Support\DayEndSummary::build($allSales, $processLogDate);

        // 7️⃣ Day end cash report (same figures as the financial report screen).
        // The drawer cash is typed on that screen and saved on the server for the working day;
        // the value sent by the browser is only used if none was saved.
        $openingCash = \App\Http\Controllers\ReportController2::savedOpeningCash();
        if ($openingCash === null && is_numeric($request->input('opening_cash'))) {
            $openingCash = (float) $request->input('opening_cash');
        }
        try {
            $cashReport = \App\Support\DayEndReports::cash(
                app(\App\Http\Controllers\ReportController2::class)->financialData(),
                $openingCash
            );
        } catch (\Throwable $e) {
            Log::error('Day end cash report failed: ' . $e->getMessage());
            $cashReport = null;
        }

        // 8️⃣ Detailed sales adjustments (before → after of every change to a printed bill)
        $adjustmentReport = \App\Support\DayEndReports::adjustments($adjustments);

        // Email Data
        $reportData = [
            'processLogDate' => $processLogDate,
            'adjustmentDate' => $adjustmentDate,
            'totalRecordsMoved' => $totalRecordsToMove,
            'sales' => $summarizedSales,
            'raw_sales' => $allSales,
            'grouped_sales' => $groupedSales,
            'adjustments' => $adjustments,
            'supplier_report' => $supplierReport,
            'totals' => $totals,
            'summary' => $summary,
            'cash_report' => $cashReport,
            'adjustment_report' => $adjustmentReport,
        ];

        DB::beginTransaction();

        try {
            // Move Sales → SalesHistory
            $historyData = [];
            $allowedColumns = (new Sale())->getFillable();
            $historyHasTimestamps = \Illuminate\Support\Facades\Schema::hasColumns('sales_histories', ['created_at', 'updated_at']);

            // Keep each insert under MySQL's placeholder limit (65535)
            $chunkSize = (int) min(500, max(1, floor(60000 / max(1, count($allowedColumns) + 2))));

            foreach ($allSales as $sale) {
                $data = $sale->only($allowedColumns);
                unset($data['id']);
                $data['bag_real_weight'] = $sale->bag_real_weight ?? 0;

                // Preserve original timestamps
                if ($historyHasTimestamps) {
                    $data['created_at'] = $sale->created_at ?? now();
                    $data['updated_at'] = $sale->updated_at ?? now();
                }

                foreach ($data as $key => $value) {
                    if (is_array($value)) {
                        $data[$key] = json_encode($value);
                    }
                }

                $historyData[] = $data;
            }

            foreach (array_chunk($historyData, $chunkSize) as $chunk) {
                SalesHistory::insert($chunk);
            }

            // Delete exactly the rows that were copied to history
            // (rows added while this was running stay for the next day process)
            foreach (array_chunk($movedSaleIds, 1000) as $idChunk) {
                Sale::whereIn('id', $idChunk)->delete();
            }

            // ✅ SAVE SELECTED DATE TO SETTINGS
            Setting::updateOrCreate(
                ['key' => 'last_day_started_date'],
                ['value' => $processLogDate]
            );

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('ProcessDay Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }

        // Send Email - one message per recipient so one bad address does not stop the others
        $sentTo = [];
        foreach ($recipientEmails as $recipient) {
            try {
                Mail::to($recipient)->send(new DayEndWeightReportMail($reportData));
                $sentTo[] = $recipient;
            } catch (\Exception $e) {
                Log::error("Day end report mail to {$recipient} failed: " . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Process complete. Moved {$totalRecordsToMove} sales records. Report emailed to " . count($sentTo) . " of " . count($recipientEmails) . " recipients.",
            'adjustment_date_used' => $adjustmentDate,
            'saved_date' => $processLogDate,
            'sales_records_moved' => $totalRecordsToMove,
            'emailed_to' => $sentTo,
            'day_verdict' => $summary['verdict']['title'],
        ]);
    }
    public function viewPublicBill($token)
    {
        $bill = DB::table('bill_links')->where('token', $token)->first();

        if (!$bill) {
            return response()->json(['message' => 'Bill not found'], 404);
        }

        return response()->json($bill);
    }
    public function bulkUpdateSupplier(Request $request)
    {
        try {
            $validated = $request->validate([
                'sale_ids' => 'required|array',
                'sale_ids.*' => 'exists:sales,id',
                'supplier_code' => 'required|string|max:255'
            ]);

            $updatedSales = [];
            foreach ($validated['sale_ids'] as $saleId) {
                $sale = Sale::find($saleId);
                $sale->supplier_code = strtoupper($validated['supplier_code']);
                $sale->save();
                $updatedSales[] = $sale;
            }

            return response()->json([
                'success' => true,
                'sales' => $updatedSales,
                'message' => count($updatedSales) . ' records updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function bulkUpdateCustomer(Request $request)
    {
        try {
            $validated = $request->validate([
                'sale_ids' => 'required|array',
                'sale_ids.*' => 'exists:sales,id',
                'customer_code' => 'required|string|max:255'
            ]);

            $updatedSales = [];
            foreach ($validated['sale_ids'] as $saleId) {
                $sale = Sale::find($saleId);
                $sale->customer_code = strtoupper($validated['customer_code']);
                $sale->save();
                $updatedSales[] = $sale;
            }

            return response()->json([
                'success' => true,
                'sales' => $updatedSales,
                'message' => count($updatedSales) . ' records updated successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
    public function getTodaysKuliya(Request $request)
    {
        try {
            // Fetch all sales with Kuliya > 0 (no date filter)
            $kuliyaRecords = Sale::where('Kuliya', '>', 0)
                ->select(
                    'id',
                    'customer_name',
                    'customer_code',
                    'bill_no',
                    'Kuliya',
                    'created_at'
                )
                ->orderBy('created_at', 'desc')
                ->get();

            // Calculate total Kuliya
            $totalKuliya = $kuliyaRecords->sum('Kuliya');

            return response()->json([
                'success' => true,
                'data' => $kuliyaRecords,
                'total' => $totalKuliya,
                'record_count' => $kuliyaRecords->count()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch Kuliya data',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    public function getAllSales2()
    {
        try {
            $currentUser = auth()->user();

            if (!$currentUser) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }

            $query = Sale::query();

            // Filter by user role if needed
            if ($currentUser->role === 'User') {
                $query->where('UniqueCode', $currentUser->dataCode());
            }

            $allSales = $query->orderBy('created_at', 'desc')->get();

            return response()->json([
                'success' => true,
                'sales' => $allSales,
                'count' => $allSales->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to fetch all sales: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch sales data.',
                'message' => $e->getMessage()
            ], 500);
        }
    }


}