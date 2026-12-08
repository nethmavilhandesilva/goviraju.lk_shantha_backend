<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Device lock: an account with device_locked = 1 can only log in from the one device whose
 * public key is stored in device_public_key (registered on its first login after locking).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'device_locked')) {
                $table->boolean('device_locked')->default(false);
            }
            if (!Schema::hasColumn('users', 'device_public_key')) {
                $table->text('device_public_key')->nullable();
            }
            if (!Schema::hasColumn('users', 'device_registered_at')) {
                $table->timestamp('device_registered_at')->nullable();
            }
        });

        // The main POS login is locked to the shop computer
        DB::table('users')->where('user_id', 'pos12345')->update(['device_locked' => true]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['device_locked', 'device_public_key', 'device_registered_at']);
        });
    }
};
