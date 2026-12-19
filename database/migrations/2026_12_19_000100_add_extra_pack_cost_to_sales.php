<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing screen tick "1 kg less + Rs. 100": the amount added to the pack cost of that line, kept
 * so later edits do not lose it. History needs it too, because Day Process copies every column.
 * The tick per item (items.deduct_one_kg) that it replaces is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'sales_histories'] as $name) {
            if (!Schema::hasColumn($name, 'extra_pack_cost')) {
                Schema::table($name, function (Blueprint $table) {
                    $table->integer('extra_pack_cost')->default(0);
                });
            }
        }

        if (Schema::hasColumn('items', 'deduct_one_kg')) {
            Schema::table('items', function (Blueprint $table) {
                $table->dropColumn('deduct_one_kg');
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'sales_histories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('extra_pack_cost');
            });
        }
    }
};
