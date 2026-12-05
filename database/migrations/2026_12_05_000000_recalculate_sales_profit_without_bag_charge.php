<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Profit used to include the bag charge (packs x pack cost) that is part of `total`.
     * Profit is the commission earned: weight x price minus the farmer total.
     * Recalculates the open sales (the ones the Supplier Profit Report reads); history is left as it is.
     */
    public function up(): void
    {
        DB::table('sales')->update([
            'profit' => DB::raw('ROUND(COALESCE(weight, 0) * COALESCE(price_per_kg, 0) - COALESCE(SupplierTotal, 0), 2)'),
        ]);
    }

    public function down(): void
    {
        // The old figures are not kept; nothing to undo.
    }
};
