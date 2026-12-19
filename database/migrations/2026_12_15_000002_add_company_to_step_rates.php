<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passport step payment per company (user, 2026-12-15): a party's Fit / Calling / Visa amounts
 * for one company, used instead of its amounts for all companies (company_id null). Existing
 * rows stay "all companies".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('step_rates', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('party_id')
                ->constrained('companies')->cascadeOnDelete();
            // Starts with party_id, so the party foreign key keeps an index.
            $table->unique(['party_id', 'company_id']);
        });
        Schema::table('step_rates', function (Blueprint $table) {
            $table->dropUnique(['party_id']);
        });
    }

    public function down(): void
    {
        Schema::table('step_rates', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
        });
        DB::table('step_rates')->whereNotNull('company_id')->delete();
        Schema::table('step_rates', function (Blueprint $table) {
            $table->unique('party_id');
            $table->dropUnique(['party_id', 'company_id']);
            $table->dropColumn('company_id');
        });
    }
};
