<?php

use App\Http\Controllers\FarmerLoanController;
use App\Http\Controllers\ReportController2;
use App\Http\Controllers\SupplierLoanController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\GrnEntryController;
use App\Http\Controllers\CustomersLoanController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\SalesEntryController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\TtsController;
use App\Models\Setting;

// ----------------------------------------------------------------------
// 🚨 PUBLIC ROUTES (No Authentication Required) 🚨
// ----------------------------------------------------------------------

// AUTH
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/login/nonce', [AuthController::class, 'loginNonce']);

// PUBLIC COMMISSION ITEM OPTIONS
Route::get('/items/options', [CommissionController::class, 'getItemOptions']);


// ----------------------------------------------------------------------
// ✅ PROTECTED ROUTES (Requires 'auth:sanctum') 
// ----------------------------------------------------------------------
Route::middleware('auth:sanctum')->group(function () {
    // SINHALA TEXT-TO-SPEECH (bill total announcement on F1 print)
    Route::post('/tts/speak', [TtsController::class, 'synthesize']);

    Route::put('/sales/bulk-update-supplier', [SupplierController::class, 'bulkUpdateSupplier']);
    // CUSTOMERS
    Route::get('/suppliers/loan-summary', [SupplierLoanController::class, 'getLoanTakenSummary']);
    Route::get('/customers', [CustomerController::class, 'apiIndex']);
    Route::post('/customers', [CustomerController::class, 'apiStore']);
    Route::post('/customers/update/{customer}', [CustomerController::class, 'apiUpdate']);
    Route::delete('/customers/{customer}', [CustomerController::class, 'apiDestroy']);
    //new supplier dashboarrd routes
    Route::get('/suppliers/all-codes', [SupplierLoanController::class, 'getAllCodes']);
    Route::get('/suppliers/full-report', [SupplierLoanController::class, 'getFarmerFullReport']);
    //Kuliya Report
    Route::get('/sales/todays-kuliya', [SalesEntryController::class, 'getTodaysKuliya']);
    //fetching sales to table bellow
    Route::get('/sales/all-sales-data', [SalesEntryController::class, 'getAllSales2']);

    // ITEMS
    Route::apiResource('items', ItemController::class);
    Route::get('items/search/{query}', [ItemController::class, 'search']);
    Route::put('items/{item}/deduct-one-kg', [ItemController::class, 'setDeductOneKg']);

    // ----------------------------------------------------------------------
    // 🆕 SUPPLIER ROUTES (Custom + Resource)
    // ----------------------------------------------------------------------

    // ✔ Custom supplier reports
    Route::get('/suppliers/bill-status-summary', [SupplierController::class, 'getSupplierBillStatusSummary']);
    Route::get('/suppliers/supplierloans', [SupplierLoanController::class, 'getSupplierBillStatusSummary2']);
    Route::get('/suppliers/{supplierCode}/details', [SupplierController::class, 'getSupplierDetails']);

    // ✔ Default REST API (index, store, update, delete)
    Route::apiResource('suppliers', SupplierController::class);
    Route::get('suppliers/search/{query}', [SupplierController::class, 'search']);


    // ----------------------------------------------------------------------
    // GRN ENTRY ROUTES
    // ----------------------------------------------------------------------
    Route::get('/grn-entries/latest', [GrnEntryController::class, 'getLatestEntries']);
    Route::get('/grn-entries/create-data', [GrnEntryController::class, 'createData']);
    Route::get('/grn-entries/code/{code}', [GrnEntryController::class, 'getByCode']);

    Route::apiResource('grn-entries', GrnEntryController::class);

    // CUSTOMER LOANS
    Route::get('/customers-loans', [CustomersLoanController::class, 'index']);
    Route::post('/customers-loans', [CustomersLoanController::class, 'store']);
    Route::get('/customers-loans/{customerId}/total', [CustomersLoanController::class, 'getCustomerLoanTotal']);
    Route::put('/customers-loans/{id}', [CustomersLoanController::class, 'update']);
    Route::delete('/customers-loans/{id}', [CustomersLoanController::class, 'destroy']);

    // GRN UPDATE
    Route::get('/not-changing-grns', [GrnEntryController::class, 'getNotChangingGRNs']);
    Route::get('/grn/balance/{code}', [GrnEntryController::class, 'getGrnBalance']);
    Route::post('/grn/store2', [GrnEntryController::class, 'store2']);
    Route::delete('/grn/delete/update/{id}', [GrnEntryController::class, 'destroyupdate']);

    // REPORTS
    Route::get('/allitems', [ReportController::class, 'fetchItems']);
    Route::get('/item-report', [ReportController::class, 'itemReport']);
    Route::post('/report/weight', [ReportController::class, 'getweight']);
    Route::get('/grncodes', [ReportController::class, 'getGrnEntries']);
    Route::post('/report/sale-code', [ReportController::class, 'getGrnSalecodereport']);
    Route::post('/reports/salesadjustment/filter', [ReportController::class, 'salesAdjustmentReport']);
    Route::get('/reports/grn-sales-overview', [ReportController::class, 'getGrnSalesOverviewReport']);
    Route::get('/reports/grn-sales-overview2', [ReportController::class, 'getGrnSalesOverviewReport2']);
    Route::get('/suppliersall', [ReportController::class, 'getSuppliers']);
    Route::get('/customersall', [ReportController::class, 'getCustomers']);
    Route::get('/bill-numbers', [ReportController::class, 'getBillNumbers']);
    Route::get('/company-info', [ReportController::class, 'getCompanyInfo']);
    Route::get('/sales-report', [ReportController::class, 'salesReport']);

    Route::prefix('reports')->group(function () {
        Route::post('/generate', [ReportController::class, 'generateReport']);
        Route::post('/download-pdf', [ReportController::class, 'downloadPDF']);
        Route::post('/download-excel', [ReportController::class, 'downloadExcel']);
    });

    // LOAN REPORT
    Route::get('/customers-loans/report', [ReportController::class, 'loanReport']);

    // GRN REPORT
    Route::get('/grn-codes', [ReportController::class, 'fetchGrnCodes']);
    Route::get('/grn-report', [ReportController::class, 'grnReport2']);
    Route::get('/financial-report', [ReportController2::class, 'getFinancialData']);
    Route::post('/financial-report/opening-cash', [ReportController2::class, 'saveOpeningCash']);

    // WhatsApp (Meta Cloud API) alerts when a printed bill is changed
    Route::get('/whatsapp/settings', [\App\Http\Controllers\WhatsAppController::class, 'getSettings']);
    Route::post('/whatsapp/settings', [\App\Http\Controllers\WhatsAppController::class, 'saveSettings']);
    Route::get('/whatsapp/logs', [\App\Http\Controllers\WhatsAppController::class, 'logs']);

    // Loan SMS (text.lk) on the loans page
    Route::get('/loan-sms/settings', [\App\Http\Controllers\LoanSmsController::class, 'getSettings']);
    Route::post('/loan-sms/settings', [\App\Http\Controllers\LoanSmsController::class, 'saveSettings']);
    Route::get('/loan-sms/balance', [\App\Http\Controllers\LoanSmsController::class, 'balance']);
    Route::get('/loan-sms/status', [\App\Http\Controllers\LoanSmsController::class, 'status']);
    Route::post('/loan-sms/monthly', [\App\Http\Controllers\LoanSmsController::class, 'sendMonthly']);
    // routes/api.php
    Route::get('/settings', function () {
        // We fetch the first record. 
        // If you have multiple keys, use: Setting::where('key', 'your_key')->first();
        $setting = Setting::first();

        if (!$setting) {
            return response()->json(['value' => 'No Data'], 404);
        }

        // Return the whole object or just the value column
        return response()->json([
            'value' => $setting->value,
            'company' => $setting->CompanyName, // Optional: if you need it later
        ]);
    });


    // SALES
    Route::get('/sales', [SalesEntryController::class, 'index']);
    Route::post('/sales', [SalesEntryController::class, 'store']);
    Route::post('/sales/bulk-store', [SalesEntryController::class, 'bulkStore']);
    Route::put('/sales/{sale}', [SalesEntryController::class, 'update']);
    Route::delete('/sales/{sale}', [SalesEntryController::class, 'destroy']);
    Route::get('/sales/next-bill-no', [SalesEntryController::class, 'nextBillNumber']);
    Route::post('/sales/email-bill', [SalesEntryController::class, 'emailBillCopy']);
    Route::post('/sales/mark-printed', [SalesEntryController::class, 'markAsPrinted']);
    Route::post('/sales/confirm-print', [SalesEntryController::class, 'confirmPrint']);
    Route::post('/sales/cancel-print', [SalesEntryController::class, 'cancelPrint']);
    Route::post('/sales/mark-all-processed', [SalesEntryController::class, 'markAllAsProcessed']);
    Route::put('/sales/{sale}/given-amount', [SalesEntryController::class, 'updateGivenAmount']);

    // CUSTOMER LOAN FETCH
    Route::post('/get-loan-amount', [SalesEntryController::class, 'getLoanAmount']);

    // COMMISSIONS (CRUD)
    Route::resource('commissions', CommissionController::class)->except(['create', 'edit']);

    //suplier bill number
    Route::get('/generate-f-series-bill', [SupplierController::class, 'generateFSeriesBill']);
    //supplier report
    Route::get('sales/profit-by-supplier', [SupplierController::class, 'getProfitBySupplier']);
    //supplier bill no
    Route::post('/suppliers/mark-as-printed', [SupplierController::class, 'marksuppliers']);
    Route::post('/suppliers/confirm-print', [SupplierController::class, 'confirmPrint']);
    Route::post('/suppliers/cancel-print', [SupplierController::class, 'cancelPrint']);
    Route::get('/suppliers/bill/{billNo}/details', [SupplierController::class, 'getBillDetails']);
    Route::get('/suppliers/{supplierCode}/unprinted-details', [SupplierController::class, 'getUnprintedDetails']);
    Route::get('/suppliers/{supplierCode}/unprinted-details2', [SupplierController::class, 'getUnprintedDetails2']);
    //Day Process
    Route::post('/sales/process-day', [SalesEntryController::class, 'processDay']);

    //loan section
    Route::get('/customers-loans/data', [CustomersLoanController::class, 'getInitialData']); // NEW: For Customers, GRN Codes
    Route::get('/customers-loans/index', [CustomersLoanController::class, 'index']); // Get today's loans

    // Loan CRUD (using the existing methods)
    Route::post('/customers-loans', [CustomersLoanController::class, 'store']);
    // Note: React will use POST with _method=PUT to hit this route
    Route::post('/customers-loans/{id}', [CustomersLoanController::class, 'updateApi']);
    Route::delete('/customers-loans/{id}', [CustomersLoanController::class, 'destroy']);

    // Utility Endpoints
    Route::get('/customers/{customerId}/loans-total', [CustomersLoanController::class, 'getTotalLoanAmount']);
    Route::get('/farmers/{supplierCode}/loans-total', [CustomersLoanController::class, 'getFarmerTotalLoanAmount']);
    Route::get('/customers-loans-total-by-name', [CustomersLoanController::class, 'getTotalLoanAmountByName']);
    Route::post('/settings/updateBalance', [CustomersLoanController::class, 'updateBalance']); // Assuming you'll add this method
    Route::get('/api/grn-entry/{code}', [CustomersLoanController::class, 'getGrnEntry']); // NEW: For item code autofill
    Route::get('/api/all-bill-nos', [CustomersLoanController::class, 'getAllBillNos']); // NEW: For bill no dropdown
    Route::put('/customers-loans/{id}', [CustomersLoanController::class, 'update']);

    //loans
    Route::post('/loan-report-results', [CustomersLoanController::class, 'getLoanReportData']);
    //update given amount
    Route::get('/sales/customer/given-amount/{customerCode}', function ($customerCode) {
        // Get the latest given_amount for this customer
        $latestSale = \App\Models\Sale::where('customer_code', $customerCode)
            ->whereNotNull('given_amount')
            ->orderBy('updated_at', 'desc')
            ->first();

        return response()->json([
            'success' => true,
            'given_amount' => $latestSale ? $latestSale->given_amount : null
        ]);
    });
    Route::middleware('auth:sanctum')->get('/supplier-report', [ReportController::class, 'getSupplierReport']);
});
//printed sales report
Route::get('/sales-report/printed', [ReportController::class, 'getPrintedReport']);
//update te supplier
Route::put('/sales/{id}/update-supplier', [SupplierController::class, 'updateSupplier']);
//tore 2 metod
Route::post('/suppliers/advance', [SupplierController::class, 'store2']);
Route::get('/suppliers/search-by-code/{code}', [SupplierController::class, 'getByCode']);
//NEW SALES REPORT
Route::get('/reports/sales-summary', [ReportController::class, 'getSalesSummary']);
Route::get('/reports/bill-details/{billNo}/{customerCode}', [ReportController::class, 'getBillDetails']);
//new farmer report
// FARMER (SUPPLIER) REPORT ROUTES
Route::get('/reports/farmers-summary', [ReportController::class, 'getFarmersSummary']);
Route::get('/reports/farmer-bill-details/{billNo}/{supplierCode}', [ReportController::class, 'getFarmerBillDetails']);
//add or create a customer record
Route::post('/customers/check-or-create', [CustomerController::class, 'checkOrCreate']);
//validation
Route::get('/customers/check-short-name/{short_name}', [CustomerController::class, 'checkShortName']);
//bill preview
Route::get('/public/bill/{token}', [SalesEntryController::class, 'viewPublicBill']);
//dob report
Route::get('/suppliers-report', [SupplierController::class, 'dobreport']);
//update supplier
Route::post('/suppliers/update-phone', [SupplierController::class, 'updatePhone']);
Route::post('/suppliers/resend-sms', [SupplierController::class, 'resendSupplierSMS']);
//supplier bill links
Route::get('/public/supplier-bill/{token}', function ($token) {
    return DB::table('supplier_bill_links')->where('token', $token)->first();
});
// Supplier Loan Routes
Route::prefix('supplier-loan')->group(function () {
    Route::post('/', [App\Http\Controllers\SupplierLoanController::class, 'store']);
    Route::get('/supplier/{code}', [App\Http\Controllers\SupplierLoanController::class, 'getBySupplier']);
    Route::get('/supplier/{code}/total', [App\Http\Controllers\SupplierLoanController::class, 'getTotalLoan']);
    Route::get('/bill/{billNo}', [App\Http\Controllers\SupplierLoanController::class, 'getByBillNo']);
    Route::put('/{id}', [App\Http\Controllers\SupplierLoanController::class, 'update']);
    Route::delete('/{id}', [App\Http\Controllers\SupplierLoanController::class, 'destroy']);
});
//farmenrs loan
Route::get('/farmer-loans/data', [FarmerLoanController::class, 'getTodayLoans']);
Route::post('/farmer-loans', [FarmerLoanController::class, 'store']);
Route::get('/farmer-loans/balance/{code}', [FarmerLoanController::class, 'getFarmerBalance']);
Route::get('/supplier-loan/search', [SupplierLoanController::class, 'findLoan']);
Route::get('/supplier-loans/report', [SupplierLoanController::class, 'getReport']);
Route::post('/suppliers/delete-loan-record', [SupplierLoanController::class, 'deleteLoanRecord']);
//bulk update in sales entry page
Route::post('/sales/bulk-update-customer', [SalesEntryController::class, 'bulkUpdateCustomer']);
Route::post('/sales/bulk-update-supplier', [SalesEntryController::class, 'bulkUpdateSupplier']);
//kuliya private function
Route::post('/sales/calculate-kuliya', [SalesEntryController::class, 'calculateKuliyaApi']);

