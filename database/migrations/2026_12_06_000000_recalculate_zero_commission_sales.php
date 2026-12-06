<?php

use App\Models\Sale;
use Illuminate\Database\Migrations\Migration;

/**
 * Commission now falls back to the fixed bands when no commissions-table rule covers the
 * price (it used to give 0). Re-apply it to open sales that were saved with 0 commission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Sale::where('price_per_kg', '>', 0)
            ->where(fn ($q) => $q->whereNull('commission_amount')->orWhere('commission_amount', 0))
            ->get()
            ->each(function (Sale $sale) {
                $sale->applyCommission();
                if ((float) $sale->commission_amount > 0) {
                    $sale->saveQuietly();
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: the old values were wrong
    }
};
