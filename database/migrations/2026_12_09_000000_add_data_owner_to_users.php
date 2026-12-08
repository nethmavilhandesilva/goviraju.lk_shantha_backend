<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * data_owner: a login with this set works on another login's data (sales are saved and listed
 * under that user_id). The unrestricted shop login shares the main POS login's dashboard.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'data_owner')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('data_owner')->nullable();
            });
        }

        DB::table('users')->where('user_id', 'shopuad0u')->update(['data_owner' => 'pos12345']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('data_owner');
        });
    }
};
