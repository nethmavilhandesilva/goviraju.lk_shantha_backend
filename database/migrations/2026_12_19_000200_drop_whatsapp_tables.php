<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** The WhatsApp alerts were removed from the system: their settings (Meta token) and log go too. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('whatsapp_logs');
        Schema::dropIfExists('whatsapp_settings');
    }

    public function down(): void
    {
        // The feature no longer exists, so there is nothing to bring back
    }
};
