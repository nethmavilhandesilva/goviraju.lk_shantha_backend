<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales adjustments also log a record deleted after its SUPPLIER bill was printed
 * (even if the customer bill was not): supplier_bill_no records that supplier bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('salesadjustments', 'supplier_bill_no')) {
            Schema::table('salesadjustments', function (Blueprint $table) {
                $table->string('supplier_bill_no')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('salesadjustments', function (Blueprint $table) {
            $table->dropColumn('supplier_bill_no');
        });
    }
};
