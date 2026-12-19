<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Items ticked in the item list: 1 kg is taken off the weight of every new sales line. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('items', 'deduct_one_kg')) {
            Schema::table('items', function (Blueprint $table) {
                $table->boolean('deduct_one_kg')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $table) {
            $table->dropColumn('deduct_one_kg');
        });
    }
};
