<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a cash payment reached the payee (user, 2026-12-24): handed over, deposited into their
 * bank (its bank fields and a deposit slip number) or sent by mobile banking (its wallet
 * fields and a transaction ID). Older cash payments were all handed over.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->string('cash_handover', 20)->nullable()->after('payment_method');
            $table->string('deposit_slip_no', 50)->nullable()->after('bank_account_number');
            $table->string('mobile_trx_id', 50)->nullable()->after('mobile_number');
        });
        DB::table('cash_payments')->where('payment_method', 'cash')->update(['cash_handover' => 'handed']);
    }

    public function down(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->dropColumn(['cash_handover', 'deposit_slip_no', 'mobile_trx_id']);
        });
    }
};
