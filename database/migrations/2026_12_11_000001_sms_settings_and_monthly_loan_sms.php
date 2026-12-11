<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loan SMS settings and monthly SMS:
 *  - sms_settings: text.lk token (encrypted) + sender ID entered on the loans page (📱 SMS → ⚙️ සැකසුම්)
 *  - loan_sms_logs: kind (entry | monthly | monthly_run) and period (YYYY-MM), so the monthly
 *    balance SMS reaches nobody twice. Safe to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sms_settings')) {
            Schema::create('sms_settings', function (Blueprint $table) {
                $table->id();
                $table->text('api_key')->nullable();          // encrypted
                $table->string('sender_id', 20)->nullable();
                $table->boolean('enabled')->default(true);
                $table->boolean('entry_sms')->default(true);   // SMS when a loan is given / settled
                $table->boolean('monthly_sms')->default(true); // monthly balance SMS
                $table->unsignedTinyInteger('monthly_day')->default(1);
                $table->string('shop_name', 60)->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->string('check_message')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('loan_sms_logs')) {
            Schema::table('loan_sms_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('loan_sms_logs', 'kind')) {
                    $table->string('kind', 20)->default('entry')->after('id');
                }
                if (!Schema::hasColumn('loan_sms_logs', 'period')) {
                    $table->string('period', 7)->nullable()->after('kind');
                }
                $table->string('phone', 30)->nullable()->change();
                $table->text('message')->nullable()->change();
            });
            try {
                Schema::table('loan_sms_logs', function (Blueprint $table) {
                    $table->index(['kind', 'period', 'party_type', 'party_key'], 'loan_sms_logs_month_idx');
                });
            } catch (\Throwable $e) {
                // index already there
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_settings');
    }
};
