<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Sales adjustments keep the kuliya too, so kuliya changes show in the adjustment report. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('salesadjustments', 'kuliya')) {
            Schema::table('salesadjustments', function (Blueprint $table) {
                $table->decimal('kuliya', 12, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('salesadjustments', function (Blueprint $table) {
            $table->dropColumn('kuliya');
        });
    }
};
