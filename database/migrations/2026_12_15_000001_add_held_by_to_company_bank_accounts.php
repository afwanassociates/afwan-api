<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who holds the account (user, 2026-12-15): empty for the company's own account, or the name of
 * the person whose account holds company money (an owner's or a partner's personal account).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_bank_accounts', function (Blueprint $table) {
            $table->string('held_by', 150)->nullable()->after('account_number');
        });
    }

    public function down(): void
    {
        Schema::table('company_bank_accounts', function (Blueprint $table) {
            $table->dropColumn('held_by');
        });
    }
};
