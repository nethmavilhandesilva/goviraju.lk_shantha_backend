<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A ticked line costs Rs. 100 in total, so its cost per pack is 100 / packs (33.33... for 3 packs).
 * The whole-number columns would cut that to 33. History too, because Day Process copies the columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'sales_histories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->double('CustomerPackCost')->nullable()->change();
                $table->double('SupplierPackCost')->default(0)->change();
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'sales_histories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->integer('CustomerPackCost')->nullable()->change();
                $table->integer('SupplierPackCost')->default(0)->change();
            });
        }
    }
};
