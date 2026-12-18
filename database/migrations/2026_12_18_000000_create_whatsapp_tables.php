<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp (Meta Cloud API) alerts when a printed bill is changed:
 *  - whatsapp_settings: one row, entered on the WhatsApp screen (access token encrypted)
 *  - whatsapp_logs: every message sent / failed
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('whatsapp_settings')) {
            Schema::create('whatsapp_settings', function (Blueprint $table) {
                $table->id();
                $table->text('access_token')->nullable();      // encrypted
                $table->string('phone_number_id', 50)->nullable();
                $table->string('recipients')->nullable();      // comma separated
                $table->string('template_name', 100)->nullable();
                $table->string('template_lang', 10)->default('si');
                $table->boolean('enabled')->default(true);
                $table->timestamp('verified_at')->nullable();
                $table->string('check_message')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('whatsapp_logs')) {
            Schema::create('whatsapp_logs', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 30);                     // bill_changed | bill_deleted | test
                $table->string('phone', 20);
                $table->text('message');
                $table->string('status', 20);                   // sent | failed
                $table->text('response')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_logs');
        Schema::dropIfExists('whatsapp_settings');
    }
};
