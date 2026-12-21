<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use Illuminate\Http\Request;
use App\Models\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use App\Models\SupplierBillNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;

class SupplierController extends Controller
{
    /**
     * Supplier codes whose bills drop the gram part of each sale's weight.
     * Add or remove codes here to turn the 500 g deduction on/off per supplier.
     * Every supplier not listed keeps the normal weight (e.g. 12.500 kg).
     */
    private const GRAM_DEDUCTION_SUPPLIERS = [
        'NVDS',
        'SANJ',
    ];

    /**
     * True when the given supplier is in the hardcoded gram-deduction list.
     */
    private function hasGramDeduction($supplierCode): bool
    {
        $code = strtoupper(trim((string) $supplierCode));
        $listed = array_map(fn ($c) => strtoupper(trim($c)), self::GRAM_DEDUCTION_SUPPLIERS);

        return $code !== '' && in_array($code, $listed, true);
    }

    /**
     * For suppliers in GRAM_DEDUCTION_SUPPLIERS only: drop the gram part of each
     * sale's weight (12.500 kg -> 12 kg) and recalculate SupplierTotal on that
     * whole-kg weight (12 x price). Other suppliers' records are left unchanged.
     * Only the in-memory records are changed; the sales table keeps the real values.
     */
    private function dropGramsFromWeights($records)
    {
        return $records->each(function ($record) {
            if (!$this->hasGramDeduction($record->supplier_code)) {
                return;
            }
            $record->weight = (int) floor((float) $record->weight);
            $record->SupplierTotal = round($record->weight * (float) $record->SupplierPricePerKg, 2);
        });
    }

    /**
     * Supplier bill SMS is only sent when the Text.lk credentials are set in .env.
     */
    private function smsCredentialsConfigured(): bool
    {
        return !empty(env('TEXTLK_SMS_API_KEY')) && !empty(env('TEXTLK_SMS_SENDER_ID'));
    }

    /**
     * Run an SMS send after the HTTP response has gone back to the browser, so the
     * bill prints straight away and a slow or failing SMS never blocks or fails it.
     */
    private function sendSmsAfterResponse(callable $send, array $context): void
    {
        app()->terminating(function () use ($send, $context) {
            try {
                $result = $send();
                \Log::info('Supplier bill SMS sent after response', $context + ['result' => $result]);
            } catch (\Throwable $e) {
                \Log::error('Supplier bill SMS failed', $context + ['error' => $e->getMessage()]);
            }
        });
    }

    public function index()
    {
        $suppliers = Supplier::all();
        return response()->json($suppliers);
    }

  public function store(Request $request)
{
    $data = $request->validate([
        'code'         => 'required|unique:suppliers',
        'name'         => 'required|string',
        'dob'          => 'required|date', // Added validation for DOB
        'address'      => 'required|string',
         'telephone_no' => 'required|string|max:20',
        'profile_pic'  => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        'nic_front'    => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        'nic_back'     => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
    ]);

    // Handle Profile Picture Upload
    if ($request->hasFile('profile_pic')) {
        $data['profile_pic'] = $request->file('profile_pic')->store('suppliers/profiles', 'public');
    }

    // Handle NIC Front Upload
    if ($request->hasFile('nic_front')) {
        $data['nic_front'] = $request->file('nic_front')->store('suppliers/nic', 'public');
    }

    // Handle NIC Back Upload
    if ($request->hasFile('nic_back')) {
        $data['nic_back'] = $request->file('nic_back')->store('suppliers/nic', 'public');
    }

    // Ensure code is uppercase
    $data['code'] = strtoupper($data['code']);
    
    // This will now include 'dob' in the creation process
    $supplier = Supplier::create($data);

    return response()->json([
        'message' => 'Supplier added successfully!', 
        'supplier' => $supplier
    ], 201);
}    public function show(Supplier $supplier)
    {
        return response()->json($supplier);
    }

   public function update(Request $request, Supplier $supplier)
{
    $data = $request->validate([
        'code'         => 'required|unique:suppliers,code,' . $supplier->id,
        'name'         => 'required|string',
        'dob'          => 'required|date', // Added DOB validation
        'address'      => 'required|string',
        'profile_pic'  => 'nullable|file|mimes:jpg,jpeg,png|max:2048',
        'nic_front'    => 'nullable|file|mimes:jpg,jpeg,png|max:2048',
        'nic_back'     => 'nullable|file|mimes:jpg,jpeg,png|max:2048',
    ]);

    // Handle File Uploads (Profile and NIC)
    foreach (['profile_pic', 'nic_front', 'nic_back'] as $field) {
        if ($request->hasFile($field)) {
            // Delete old file if it exists
            if ($supplier->$field) {
                \Storage::disk('public')->delete($supplier->$field);
            }
            
            // Set storage path based on field type
            $path = ($field === 'profile_pic') ? 'suppliers/profiles' : 'suppliers/nic';
            $data[$field] = $request->file($field)->store($path, 'public');
        }
    }

    // Ensure code is always uppercase
    $data['code'] = strtoupper($data['code']);
    
    // Update the supplier record
    $supplier->update($data);

    return response()->json([
        'message' => 'Supplier updated successfully!', 
        'supplier' => $supplier
    ]);
}
    public function destroy(Supplier $supplier)
    {
        $supplier->delete();
        return response()->json(['message' => 'Supplier deleted successfully!']);
    }

    public function search($query)
    {
        $suppliers = Supplier::where('code', 'LIKE', $query . '%')
                    ->orWhere('name', 'LIKE', $query . '%')
                    ->orWhere('address', 'LIKE', '%' . $query . '%')
                    ->get();
        
        return response()->json($suppliers);
    }
   public function getSupplierBillStatusSummary()
{
    // 1. Get all distinct PRINTED bills (where a bill number has been successfully assigned and printed)
    $printedBills = Sale::select('supplier_code', 'supplier_bill_no')
    ->where('supplier_bill_printed', 'Y')
    ->whereNotNull('supplier_bill_no') // Essential guard: must have a bill number
    ->groupBy('supplier_code', 'supplier_bill_no')
    ->get();
        
    $unprintedBills = Sale::select('supplier_code')
        ->where(function ($query) {
            $query->where('supplier_bill_printed', 'N')
                  ->orWhereNull('supplier_bill_printed'); // Includes records not yet processed
        })
        ->whereNotNull('supplier_code') // Only include records assigned to a supplier
        ->groupBy('supplier_code') // Group only by code, as there is no bill_no yet
        ->get(); 
        
    // 3. Return the data as JSON
    return response()->json([
        'printed' => $printedBills->toArray(),
        'unprinted' => $unprintedBills->toArray(),
    ]);
}
  public function getSupplierDetails($supplierCode)
{
    Log::info('getSupplierDetails METHOD TRIGGERED', [
        'supplierCode' => $supplierCode,
        'route' => request()->path(),
        'method' => request()->method(),
        'user_id' => auth()->id(),
    ]);

    try {
        $details = Sale::select(
            'supplier_code',
            'id',
            'customer_code',
            'item_name',
            'weight',
            'price_per_kg',
            'commission_amount',
            'total',
            'packs',
            'bill_no',
            'SupplierTotal',
            'SupplierPricePerKg',
            'SupplierPackCost',
            'CustomerPackLabour',
            'supplier_bill_printed',
            'CustomerPackCost',
            'supplier_bill_no',
            'profile_pic',
            'nic_front',
            'nic_back',
            DB::raw('DATE(created_at) as Date')
        )
        ->where('supplier_code', $supplierCode)
        ->get();

        Log::info('getSupplierDetails QUERY SUCCESS', [
            'records' => $details->count()
        ]);

        return response()->json($details);

    } catch (\Throwable $e) {
        Log::error('getSupplierDetails FAILED', [
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        throw $e;
    }
}
public function generateFSeriesBill(): JsonResponse
    {
        try {
            $newBillNo = DB::transaction(function () {
                
                // --- CORRECTED CODE START ---
                // 1. Get the single counter row (ID 1), applying the lock, and immediately fetching the result.
                $counter = SupplierBillNumber::where('id', 1)->lockForUpdate()->first(); 
                // --- CORRECTED CODE END ---

                if (!$counter) {
                    throw new \Exception("Bill counter configuration missing. Please check the 'supplier_bill_numbers' table.");
                }

                // 2. Increment the number (This is now safe as $counter is a Model instance)
                $nextNumber = $counter->last_number + 1;
                $newBillNo = $counter->prefix . $nextNumber;

                // 3. Update the counter
                $counter->last_number = $nextNumber;
                $counter->save();

                return $newBillNo;
            });

            // 4. Respond with the new number
            return response()->json([
                'new_bill_no' => $newBillNo,
            ]);

        } catch (\Exception $e) {
            \Log::error('Error generating sequential bill number: ' . $e->getMessage());
            return response()->json([
                'error' => 'Failed to generate sequential bill number. ' . $e->getMessage()
            ], 500);
        }
    }
    public function getProfitBySupplier(Request $request)
    {
        try {
            // Open day: sales. A date range (start_date / end_date, Y-m-d): those days' records,
            // from sales history (past days) and sales (the open day).
            $from = $request->query('start_date');
            $to = $request->query('end_date');
            $valid = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
            if ($valid($from) && $valid($to)) {
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }
                $rows = collect([Sale::class, \App\Models\SalesHistory::class])->flatMap(fn ($model) => $model::whereBetween('Date', [$from, $to])
                    ->select('supplier_code')
                    ->selectRaw('SUM(profit) as total_profit')
                    ->selectRaw('SUM(COALESCE(Kuliya, 0)) as total_kuliya')
                    ->groupBy('supplier_code')
                    ->get());

                $profitReport = $rows->groupBy('supplier_code')->map(fn ($g, $code) => [
                    'supplier_code' => $g->first()->supplier_code,
                    'total_profit' => round($g->sum(fn ($r) => (float) $r->total_profit), 2),
                    'total_kuliya' => round($g->sum(fn ($r) => (float) $r->total_kuliya), 2),
                ])->sortByDesc('total_profit')->values();

                return response()->json($profitReport);
            }

            // Eloquent/Query Builder aggregation:
            // SELECT supplier_code, SUM(profit) AS total_profit FROM sales GROUP BY supplier_code
            $profitReport = Sale::select('supplier_code')
                ->selectRaw('SUM(profit) as total_profit')
                ->selectRaw('SUM(COALESCE(Kuliya, 0)) as total_kuliya') // each supplier's kuliya
                ->groupBy('supplier_code')
                ->orderByDesc('total_profit') // Optional: Order by highest profit
                ->get();

            // The resulting collection is automatically formatted as JSON:
            // [{"supplier_code": "SUP001", "total_profit": "1500.50"}, ...]
            return response()->json($profitReport);

        } catch (\Exception $e) {
            // Log the error for debugging
            \Log::error('Error fetching profit by supplier:', ['exception' => $e->getMessage()]);

            return response()->json([
                'message' => 'Failed to fetch profit report data.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
   public function marksuppliers(Request $request)
{
    \Log::info('marksuppliers endpoint hit', [
        'request_data' => $request->all(),
        'headers' => $request->headers->all()
    ]);
    
    $validated = $request->validate([
        'transaction_ids' => 'required|array',
        'telephone_no'   => 'nullable|string',
        'advance_amount' => 'required|numeric',
        'supplier_code'  => 'required|string'
    ]);

    \Log::info('Validation passed', ['validated' => $validated]);

    $ids = $validated['transaction_ids'];
    if ($blocked = Sale::blockedPriceResponse($ids)) {
        return $blocked;
    }

    // defer_sms: the page prints first and then calls confirm-print (send SMS) or
    // cancel-print (put the bill back to unprinted). Without it: old behaviour.
    $deferSms = $request->boolean('defer_sms');

    try {
        DB::beginTransaction();
        \Log::info('Transaction started', ['ids' => $ids]);

        // 1. Generate Bill Number
        $counter = SupplierBillNumber::where('id', 1)->lockForUpdate()->first();
        if (!$counter) {
            \Log::error('SupplierBillNumber not found');
            throw new \Exception('Supplier bill counter not found');
        }
        
        $billNumber = $counter->last_number + 1;
        $finalBillNo = $counter->prefix . $billNumber;
        $counter->increment('last_number');
        \Log::info('Bill number generated', ['bill_no' => $finalBillNo]);

        // 2. Snapshot current data for the public link
        $salesRecords = $this->dropGramsFromWeights(Sale::whereIn('id', $ids)->get());
        \Log::info('Sales records fetched', ['count' => $salesRecords->count()]);

        // Remember the state before printing so a cancelled print can be undone
        $previousState = Sale::whereIn('id', $ids)
            ->get(['id', 'supplier_bill_printed', 'supplier_bill_no'])
            ->map(fn ($sale) => [
                'id' => $sale->id,
                'supplier_bill_printed' => $sale->supplier_bill_printed,
                'supplier_bill_no' => $sale->supplier_bill_no,
            ])->all();

        // 3. Mark records as printed
        $updated = Sale::whereIn('id', $ids)->update([
            'supplier_bill_no' => $finalBillNo,
            'supplier_bill_printed' => 'Y',
        ]);
        \Log::info('Records updated', ['updated_count' => $updated]);

        // 4. Create Public Link Token
        $token = Str::random(40);
        DB::table('supplier_bill_links')->insert([
            'token'         => $token,
            'bill_no'       => $finalBillNo,
            'sales_data'    => $salesRecords->toJson(),
            'advance_amount'=> $validated['advance_amount'],
            'supplier_code' => $validated['supplier_code'],
            'created_at'    => now(),
        ]);
        \Log::info('Public link created', ['token' => $token]);

        DB::commit();
        \Log::info('Transaction committed');

        if ($deferSms) {
            // Kept for 1 hour: enough for the print dialog + the "did it print?" answer
            Cache::put("supplier-print:{$token}", [
                'previous' => $previousState,
                'bill_no' => $finalBillNo,
                'bill_number' => $billNumber,
                'validated' => $validated,
            ], now()->addHour());

            return response()->json(['new_bill_no' => $finalBillNo, 'token' => $token, 'print_token' => $token, 'sms' => 'pending_print']);
        }

        // 5. SEND SMS VIA TEXT.LK - after the response, so the bill prints first.
        //    Skipped when there is no phone number or no Text.lk credentials in .env.
        if (empty($validated['telephone_no'])) {
            $smsStatus = 'skipped_no_phone';
            \Log::warning('No telephone number provided, SMS not sent');
        } elseif (!$this->smsCredentialsConfigured()) {
            $smsStatus = 'skipped_no_credentials';
            \Log::warning('Text.lk credentials not set in .env, SMS not sent', ['bill_no' => $finalBillNo]);
        } else {
            $smsStatus = 'queued';
            $this->sendSmsAfterResponse(
                fn () => $this->sendTextLKSMS($validated, $finalBillNo, $salesRecords, $token),
                ['bill_no' => $finalBillNo, 'telephone' => $validated['telephone_no']]
            );
        }

        return response()->json(['new_bill_no' => $finalBillNo, 'token' => $token, 'sms' => $smsStatus]);

    } catch (\Exception $e) {
        DB::rollBack();
        \Log::error('marksuppliers error', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
        return response()->json(['error' => $e->getMessage()], 500);
    }
}

/**
 * The bill printed (user answered "yes" after the print dialog): send the SMS,
 * after the response and only when Text.lk is configured.
 */
public function confirmPrint(Request $request)
{
    $request->validate(['print_token' => 'required|string']);

    $pending = Cache::pull("supplier-print:{$request->print_token}");
    if (!$pending) {
        return response()->json(['error' => 'Print request not found or expired.'], 404);
    }

    $validated = $pending['validated'];

    if (empty($validated['telephone_no'])) {
        return response()->json(['sms' => 'skipped_no_phone']);
    }
    if (!$this->smsCredentialsConfigured()) {
        \Log::warning('Text.lk credentials not set in .env, SMS not sent', ['bill_no' => $pending['bill_no']]);
        return response()->json(['sms' => 'skipped_no_credentials']);
    }

    $salesRecords = $this->dropGramsFromWeights(Sale::whereIn('id', $validated['transaction_ids'])->get());
    $this->sendSmsAfterResponse(
        fn () => $this->sendTextLKSMS($validated, $pending['bill_no'], $salesRecords, $request->print_token),
        ['bill_no' => $pending['bill_no'], 'telephone' => $validated['telephone_no']]
    );

    return response()->json(['sms' => 'queued']);
}

/**
 * The bill did not print (user answered "no"): put the records back in the unprinted
 * section, remove the bill link, and free the bill number if nothing used a later one.
 */
public function cancelPrint(Request $request)
{
    $request->validate(['print_token' => 'required|string']);

    $pending = Cache::get("supplier-print:{$request->print_token}");
    if (!$pending) {
        return response()->json(['error' => 'Print request not found or expired.'], 404);
    }

    DB::transaction(function () use ($pending, $request) {
        foreach ($pending['previous'] as $prev) {
            Sale::where('id', $prev['id'])->update([
                'supplier_bill_printed' => $prev['supplier_bill_printed'] === 'Y' ? 'Y' : 'N',
                'supplier_bill_no' => $prev['supplier_bill_no'],
            ]);
        }

        DB::table('supplier_bill_links')->where('token', $request->print_token)->delete();

        $counter = SupplierBillNumber::where('id', 1)->lockForUpdate()->first();
        if ($counter && (int) $counter->last_number === (int) $pending['bill_number']) {
            $counter->decrement('last_number');
        }
    });

    Cache::forget("supplier-print:{$request->print_token}");

    return response()->json(['message' => 'Bill moved back to unprinted.']);
}

private function sendTextLKSMS($data, $billNo, $records, $token)
{
    // 1. Calculate totals for the message
    $total = $records->sum('SupplierTotal');
    $net = $total - $data['advance_amount'];
    
    // 2. Build the Public View URL
    $baseUrl = rtrim(env('APP_FRONTEND_URL'), '/');
    $url = "{$baseUrl}/view-supplier-bill/{$token}";

    // 3. Build Item Summary String
    $summary = $records->groupBy('item_name')->map(function ($group) {
        $weight = number_format($group->sum('weight'), 2);
        return $group->first()->item_name . ":" . $weight . "kg/" . $group->sum('packs');
    })->implode("\n");

    // 4. Construct the Final Message - NOW INCLUDING ADVANCE AMOUNT EXPLICITLY
    $message = "Supplier Bill\n" .  // Fixed typo from "supplirer" to "Supplier"
               "Bill #{$billNo}\n" .
               "{$summary}\n" .
               "Total: Rs. " . number_format($total, 2) . "\n" .
               "Advance: Rs. " . number_format($data['advance_amount'], 2) . "\n" .  // Explicitly showing advance
               "Net Payable: Rs. " . number_format($net, 2) . "\n" .
               "View Bill: {$url}";

    // 5. Clean the phone number
    $recipient = preg_replace('/[^0-9]/', '', $data['telephone_no']);
    
    // Log the SMS attempt for debugging
    \Log::info('Attempting to send SMS', [
        'bill_no' => $billNo,
        'recipient' => $recipient,
        'advance_amount' => $data['advance_amount'],
        'total' => $total,
        'net' => $net,
        'message' => $message,
        'api_key_present' => !empty(env('TEXTLK_SMS_API_KEY')),
        'sender_id' => env('TEXTLK_SMS_SENDER_ID')
    ]);

    // 6. Execute Text.lk API Call
    try {
        $response = \Illuminate\Support\Facades\Http::withHeaders([
            'Authorization' => 'Bearer ' . env('TEXTLK_SMS_API_KEY'),
            'Accept'        => 'application/json',
        ])->post('https://app.text.lk/api/v3/sms/send', [
            'recipient' => $recipient,
            'sender_id' => env('TEXTLK_SMS_SENDER_ID'),
            'type'      => 'plain',
            'message'   => $message,
        ]);
        
        \Log::info('Text.lk API Response', [
            'status' => $response->status(),
            'body' => $response->json()
        ]);
        
        return $response;
    } catch (\Exception $e) {
        \Log::error('Text.lk API Error', [
            'error' => $e->getMessage()
        ]);
        throw $e;
    }
}
    /**
     * Get details for a specific bill number
     */
    public function getUnprintedDetails($supplierCode): JsonResponse
    {
        try {
            // Requirement: Records for the given supplier_code where supplier_bill_printed is 'N' or NULL.
            $details = Sale::select(
                'id', 
                'supplier_code',
                'customer_code',
                'item_name',
                'weight',
                'price_per_kg',
                'commission_amount',
                'total', // Assuming this is for customer sale total
                'packs',
                'bill_no', // Original customer bill no
                'SupplierTotal', // Supplier's gross total for the sale
                'SupplierPricePerKg',
                'SupplierPackCost',
                'CustomerPackCost',
                'supplier_bill_printed',
                'supplier_bill_no',
                'loan_taken',
                DB::raw('DATE(created_at) as Date')
            )
            ->where('supplier_code', $supplierCode)
            ->where(function ($query) {
                $query->where('supplier_bill_printed', 'N')
                      ->orWhereNull('supplier_bill_printed');
            })
            ->whereNotNull('supplier_code') // Ensure a supplier code is present
            ->get();

            $this->dropGramsFromWeights($details);

            return response()->json($details);

        } catch (\Exception $e) {
            Log::error("Error fetching unprinted details for supplier {$supplierCode}: " . $e->getMessage());
            return response()->json([
                'error' => 'Failed to fetch unprinted details',
                'details' => $e->getMessage()
            ], 500);
        }
    }
      public function getUnprintedDetails2($supplierCode): JsonResponse
    {
        try {
            // Requirement: Records for the given supplier_code where supplier_bill_printed is 'N' or NULL.
            $details = Sale::select(
                'id', 
                'supplier_code',
                'customer_code',
                'item_name',
                'weight',
                'price_per_kg',
                'commission_amount',
                'total', // Assuming this is for customer sale total
                'packs',
                'bill_no', // Original customer bill no
                'SupplierTotal', // Supplier's gross total for the sale
                'SupplierPricePerKg',
                'SupplierPackCost',
                'supplier_bill_printed',
                'CustomerPackCost',
                'supplier_bill_no',
                'loan_taken',
                DB::raw('DATE(created_at) as Date')
            )
            ->where('supplier_code', $supplierCode)
            ->where('supplier_bill_printed', 'Y')
             ->where('loan_taken', 'Y')
            ->whereNotNull('supplier_code') // Ensure a supplier code is present
            ->get();

            return response()->json($details);

        } catch (\Exception $e) {
            Log::error("Error fetching unprinted details for supplier {$supplierCode}: " . $e->getMessage());
            return response()->json([
                'error' => 'Failed to fetch unprinted details',
                'details' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get details for a specific supplier bill number.
     * This is used when clicking a bill in the 'Printed Bills' section.
     */
    public function getBillDetails($billNo): JsonResponse
    {
        try {
            // Requirement: Records with the exact supplier_bill_no and marked 'Y'.
            $details = Sale::select(
                'id',
                'supplier_code',
                'customer_code',
                'item_name',
                'weight',
                'price_per_kg',
                'commission_amount',
                'total', // Assuming this is for customer sale total
                'packs',
                'bill_no', // Original customer bill no
                'SupplierTotal', // Supplier's gross total for the sale
                'SupplierPricePerKg',
                'CustomerPackCost',
                'SupplierPackCost',
                'supplier_bill_printed',
                'supplier_bill_no',
                DB::raw('DATE(created_at) as Date')
            )
            ->where('supplier_bill_no', $billNo)
            ->where('supplier_bill_printed', 'Y')
            ->get();

            $this->dropGramsFromWeights($details);

            return response()->json($details);

        } catch (\Exception $e) {
            Log::error("Error fetching details for bill {$billNo}: " . $e->getMessage());
            return response()->json([
                'error' => 'Failed to fetch bill details',
                'details' => $e->getMessage()
            ], 500);
        }
    }
    public function updateSupplier(Request $request, $id)
{
    $request->validate([
        'supplier_code' => 'required|string',
        'customer_code' => 'nullable|string' // 🚀 Allow optional customer code
    ]);

    $sale = Sale::findOrFail($id);
    
    // Update supplier_code
    $sale->supplier_code = $request->supplier_code;
    
    // 🚀 Only update customer_code if a value was sent
    if ($request->filled('customer_code')) {
        $sale->customer_code = $request->customer_code;
    }
    
    $sale->save();

    return response()->json([
        'message' => 'Record updated successfully',
        'data' => $sale
    ], 200);
}
public function store2(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string',
            'advance_amount' => 'required|numeric|min:0',
        ]);

        // Logic: Find by 'code', update or create with the 'advance_amount'
        $supplier = Supplier::updateOrCreate(
            ['code' => $validated['code']],
            ['advance_amount' => $validated['advance_amount']]
        );

        return response()->json([
            'message' => 'Supplier data saved successfully!',
            'data' => $supplier
        ], 200);
    }
    public function getByCode($code) {
    return Supplier::where('code', $code)->firstOrFail();
}
// SupplierController.php

public function dobreport(Request $request)
{
    $query = Supplier::query();

    // 1. Filter by Today's Birthdays
    if ($request->has('today_birthday') && $request->today_birthday == 'true') {
        $today = now()->format('m-d'); // Get current Month and Day
        $query->whereRaw("DATE_FORMAT(dob, '%m-%d') = ?", [$today]);
    } 
    // 2. Filter by Date Range (if provided)
    elseif ($request->has('start_date') && $request->has('end_date')) {
        $query->whereBetween('dob', [$request->start_date, $request->end_date]);
    }

    // Select only the requested columns
    $suppliers = $query->select('id', 'code', 'name', 'dob')->get();

    return response()->json($suppliers);
}
// app/Http/Controllers/SupplierController.php

public function updatePhone(Request $request) {
    $validated = $request->validate([
        'code' => 'required|string',
        'telephone_no' => 'required|string',
    ]);

    // Finds by 'code', updates or creates with 'telephone_no'
    $supplier = Supplier::updateOrCreate(
        ['code' => $validated['code']],
        ['telephone_no' => $validated['telephone_no']]
    );

    return response()->json([
        'message' => 'සැපයුම්කරුගේ දුරකථන අංකය යාවත්කාලීන විය!',
        'supplier' => $supplier
    ]);
}
public function resendSupplierSMS(Request $request)
{
    \Log::info('resendSupplierSMS endpoint hit', [
        'request_data' => $request->all(),
        'headers' => $request->headers->all()
    ]);
    
    $validated = $request->validate([
        'bill_no' => 'required|string',
        'telephone_no' => 'required|string',
        'supplier_code' => 'required|string',
        'transaction_ids' => 'required|array',
        'advance_amount' => 'required|numeric',
        'is_reprint' => 'boolean'
    ]);

    try {
        // Fetch the CURRENT sales records for this bill with updated data
        $salesRecords = $this->dropGramsFromWeights(Sale::whereIn('id', $validated['transaction_ids'])->get());
        
        if ($salesRecords->isEmpty()) {
            return response()->json(['error' => 'No records found'], 404);
        }

        \Log::info('Sales records fetched for reprint', [
            'count' => $salesRecords->count(),
            'bill_no' => $validated['bill_no']
        ]);

        // Check if there's an existing token for this bill
        $existingLink = DB::table('supplier_bill_links')
            ->where('bill_no', $validated['bill_no'])
            ->first();

        // IMPORTANT: Update the existing link with new data or create new one
        if ($existingLink) {
            // Update the existing link with current data
            DB::table('supplier_bill_links')
                ->where('bill_no', $validated['bill_no'])
                ->update([
                    'sales_data' => $salesRecords->toJson(),
                    'advance_amount' => $validated['advance_amount'],
                    'supplier_code' => $validated['supplier_code'],
                    'updated_at' => now(),
                ]);
            
            $token = $existingLink->token;
            \Log::info('Updated existing bill link with current data', [
                'bill_no' => $validated['bill_no'],
                'token' => $token
            ]);
        } else {
            // Create new link if doesn't exist
            $token = $this->createNewBillLink($validated, $salesRecords);
        }

        // Send SMS with updated data - after the response, and only when Text.lk is configured
        if (!$this->smsCredentialsConfigured()) {
            \Log::warning('Text.lk credentials not set in .env, reprint SMS not sent', ['bill_no' => $validated['bill_no']]);

            return response()->json([
                'success' => true,
                'sms' => 'skipped_no_credentials',
                'message' => 'Bill link updated; SMS not sent (no SMS credentials configured)',
                'token' => $token
            ]);
        }

        $this->sendSmsAfterResponse(
            fn () => $this->sendReprintSMS($validated, $salesRecords, $token),
            ['bill_no' => $validated['bill_no'], 'telephone' => $validated['telephone_no']]
        );

        return response()->json([
            'success' => true,
            'sms' => 'queued',
            'message' => 'SMS is being sent with updated bill data',
            'token' => $token
        ]);

    } catch (\Exception $e) {
        \Log::error('resendSupplierSMS error', [
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
        return response()->json(['error' => $e->getMessage()], 500);
    }
}

private function createNewBillLink($data, $records)
{
    $token = Str::random(40);
    
    DB::table('supplier_bill_links')->insert([
        'token' => $token,
        'bill_no' => $data['bill_no'],
        'sales_data' => $records->toJson(),
        'advance_amount' => $data['advance_amount'],
        'supplier_code' => $data['supplier_code'],
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    
    return $token;
}

private function sendReprintSMS($data, $records, $token)
{
    // Calculate totals with current data
    $total = $records->sum('SupplierTotal');
    $net = $total - $data['advance_amount'];
    
    // Build the Public View URL
    $baseUrl = rtrim(env('APP_FRONTEND_URL'), '/');
    $url = "{$baseUrl}/view-supplier-bill/{$token}";

    // Build Item Summary String with current data
    $summary = $records->groupBy('item_name')->map(function ($group) {
        $weight = number_format($group->sum('weight'), 2);
        $packs = $group->sum('packs');
        return $group->first()->item_name . ":" . $weight . "kg/" . $packs;
    })->implode("\n");

    // Message with clear indication of updated data
    if (isset($data['is_reprint']) && $data['is_reprint']) {
        $message = "🔄 REPRINT - Supplier Bill (UPDATED)\n" .
                   "Bill #{$data['bill_no']} (Reprinted)\n" .
                   "{$summary}\n" .
                   "Total: Rs. " . number_format($total, 2) . "\n" .
                   "Advance: Rs. " . number_format($data['advance_amount'], 2) . "\n" .
                   "Net: Rs. " . number_format($net, 2) . "\n" .
                   "View Updated Bill: {$url}\n" .
                   "Please check the updated details.";
    } else {
        $message = "Supplier Bill\n" .
                   "Bill #{$data['bill_no']}\n" .
                   "{$summary}\n" .
                   "Total: Rs. " . number_format($total, 2) . "\n" .
                   "Advance: Rs. " . number_format($data['advance_amount'], 2) . "\n" .
                   "Net: Rs. " . number_format($net, 2) . "\n" .
                   "View Bill: {$url}";
    }

    // Clean the phone number
    $recipient = preg_replace('/[^0-9]/', '', $data['telephone_no']);
    
    \Log::info('Attempting to send reprint SMS with updated data', [
        'bill_no' => $data['bill_no'],
        'recipient' => $recipient,
        'advance_amount' => $data['advance_amount'],
        'total' => $total,
        'net' => $net,
        'is_reprint' => $data['is_reprint'] ?? false
    ]);

    // Execute Text.lk API Call
    try {
        $response = \Illuminate\Support\Facades\Http::withHeaders([
            'Authorization' => 'Bearer ' . env('TEXTLK_SMS_API_KEY'),
            'Accept' => 'application/json',
        ])->post('https://app.text.lk/api/v3/sms/send', [
            'recipient' => $recipient,
            'sender_id' => env('TEXTLK_SMS_SENDER_ID'),
            'type' => 'plain',
            'message' => $message,
        ]);
        
        \Log::info('Text.lk API Response for reprint', [
            'status' => $response->status(),
            'body' => $response->json()
        ]);
        
        return $response;
    } catch (\Exception $e) {
        \Log::error('Text.lk API Error for reprint', [
            'error' => $e->getMessage()
        ]);
        throw $e;
    }
}
public function bulkUpdateSupplier(Request $request)
{
    $validated = $request->validate([
        'transaction_ids' => 'required|array',
        'transaction_ids.*' => 'exists:sales,id',
        'supplier_code'   => 'nullable|string',
        'customer_code'   => 'nullable|string'
    ]);

    if (!$request->filled('supplier_code') && !$request->filled('customer_code')) {
        return response()->json([
            'error' => 'Provide at least one of supplier_code or customer_code.'
        ], 422);
    }

    try {
        $updateData = [];

        if ($request->filled('supplier_code')) {
            $updateData['supplier_code'] = strtoupper($validated['supplier_code']);
        }

        if ($request->filled('customer_code')) {
            $updateData['customer_code'] = strtoupper($validated['customer_code']);
        }

        // Mass update all IDs sent from React
        $updatedCount = Sale::whereIn('id', $validated['transaction_ids'])
            ->update($updateData);

        // A mass update skips model events, so re-apply the commission rules
        // (a new supplier can fall under a different rule).
        if (isset($updateData['supplier_code'])) {
            Sale::recalculateCommissionFor($validated['transaction_ids']);
        }

        return response()->json([
            'message' => 'ගනුදෙනු ' . $updatedCount . ' ක් යාවත්කාලීන කරන ලදී.',
            'updated_count' => $updatedCount
        ], 200);

    } catch (\Exception $e) {
        return response()->json(['error' => $e->getMessage()], 500);
    }
}
 

}