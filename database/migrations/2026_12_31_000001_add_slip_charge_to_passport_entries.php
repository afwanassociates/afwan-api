<?php

use App\Models\PassportEntry;
use App\Support\PassportLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Medical slip charge (user, 2026-12-31): a reference pays a fixed amount for each medical
     * slip issued, on top of the passport price (৳3,700 to start; the accounts head can change
     * it, for new slips only). Locked on the passport when its first slip is issued and still
     * owed if it is unfit or returned; only clearing the slip removes it. Passports that
     * already have a slip are charged too, dated their slip date.
     */
    public function up(): void
    {
        Schema::table('passport_entries', function (Blueprint $table) {
            $table->decimal('slip_charge', 15, 2)->nullable()->after('return_step');
        });

        DB::transaction(function () {
            if (! DB::table('app_settings')->where('key', 'medical_slip_charge')->exists()) {
                DB::table('app_settings')->insert(['key' => 'medical_slip_charge', 'value' => '3700.00', 'created_at' => now(), 'updated_at' => now()]);
            }
            Cache::forget('app_settings');
            $slipped = DB::table('passport_entries')->whereNotNull('medical_slip_date');
            (clone $slipped)->update(['slip_charge' => '3700.00']);
            PassportLedger::syncAll(PassportEntry::withTrashed()->whereNotNull('medical_slip_date'));
        });
    }

    public function down(): void
    {
        DB::table('party_transactions')->where('step_key', 'slip')->delete();
        Schema::table('passport_entries', function (Blueprint $table) {
            $table->dropColumn('slip_charge');
        });
        DB::table('app_settings')->where('key', 'medical_slip_charge')->delete();
        Cache::forget('app_settings');
    }
};
