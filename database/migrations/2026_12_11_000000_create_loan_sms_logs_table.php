<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Every loan SMS sent (or that failed) from the loans page, for checking later. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('loan_sms_logs')) {
            Schema::create('loan_sms_logs', function (Blueprint $table) {
                $table->id();
                $table->string('party_type', 20);          // customer | farmer
                $table->string('party_key', 100);          // customer id / supplier code
                $table->string('party_name')->nullable();
                $table->string('phone', 20);
                $table->decimal('balance', 15, 2)->nullable();
                $table->unsignedBigInteger('income_expense_id')->nullable()->index();
                $table->text('message');
                $table->string('status', 20);              // sent | failed
                $table->text('response')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('loan_sms_logs');
    }
};
