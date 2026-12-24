<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who took the cash on a cash-in-hand payment (user, 2026-12-15): name, mobile and NID or
 * passport number. Older payments and bank / mobile banking ones have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->string('received_by_name', 150)->nullable()->after('mobile_number');
            $table->string('received_by_mobile', 20)->nullable()->after('received_by_name');
            $table->string('received_by_nid_passport', 50)->nullable()->after('received_by_mobile');
        });
    }

    public function down(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->dropColumn(['received_by_name', 'received_by_mobile', 'received_by_nid_passport']);
        });
    }
};
