<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Backups made by `php artisan sales:restore-history`: the exact sales_histories rows
     * that were moved back into sales, so `--undo` can put them back unchanged.
     */
    public function up(): void
    {
        Schema::create('sales_history_restores', function (Blueprint $table) {
            $table->id();
            $table->date('restore_date');
            $table->longText('history_rows');           // original rows, every column, as JSON
            $table->longText('sales_ids')->nullable();  // ids the rows got in the sales table
            $table->timestamp('restored_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index('restore_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_history_restores');
    }
};
