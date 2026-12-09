<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drawer cash at the start of each working day, typed on the day-end (financial) report.
 * Kept on the server so the day end email uses the same figure whichever computer runs Process Day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('day_opening_cash')) {
            Schema::create('day_opening_cash', function (Blueprint $table) {
                $table->id();
                $table->date('date')->unique();
                $table->decimal('amount', 14, 2)->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('day_opening_cash');
    }
};
