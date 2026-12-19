<?php

use App\Support\PassportLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A reference's ledger is charged for each step done on a passport (Fit, Calling, Visa,
     * Flight) instead of the whole visa price when the passport is entered (user, 2026-12-19).
     * The old price lines (made by the system) are replaced; no other line changes.
     */
    public function up(): void
    {
        Schema::table('party_transactions', function (Blueprint $table) {
            $table->string('step_key', 30)->nullable()->after('passport_entry_id');
            $table->unique(['passport_entry_id', 'step_key']);
        });
        Schema::table('party_transactions', function (Blueprint $table) {
            $table->dropUnique(['passport_entry_id']);
        });

        DB::transaction(function () {
            DB::table('party_transactions')->whereNotNull('passport_entry_id')->delete();
            PassportLedger::syncAll();
        });
    }

    /** Back to one line with the whole price (or return charge) per passport. */
    public function down(): void
    {
        $first = DB::table('party_transactions')->whereNotNull('passport_entry_id')
            ->groupBy('passport_entry_id')->selectRaw('passport_entry_id, min(date) as date')->pluck('date', 'passport_entry_id');
        DB::table('party_transactions')->whereNotNull('passport_entry_id')->delete();

        Schema::table('party_transactions', function (Blueprint $table) {
            $table->unique('passport_entry_id');
        });
        Schema::table('party_transactions', function (Blueprint $table) {
            $table->dropUnique(['passport_entry_id', 'step_key']);
            $table->dropColumn('step_key');
        });

        DB::table('passport_entries as p')
            ->leftJoin('companies as c', 'c.id', '=', 'p.company_id')
            ->whereNull('p.deleted_at')
            ->whereNotNull('p.reference_id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('p.current_return_id')->whereNotNull('p.price'))
                ->orWhere(fn ($q) => $q->whereNotNull('p.current_return_id')->where('p.return_charge', '>', 0)))
            ->orderBy('p.id')
            ->get(['p.id', 'p.entry_no', 'p.passport_name', 'p.reference_id', 'p.price', 'p.current_return_id', 'p.return_charge', 'p.created_at', 'c.name as company'])
            ->each(fn (object $p) => DB::table('party_transactions')->insert([
                'party_id' => $p->reference_id,
                'passport_entry_id' => $p->id,
                'date' => $first[$p->id] ?? substr((string) $p->created_at, 0, 10),
                'type' => 'receivable',
                'amount' => $p->current_return_id !== null ? $p->return_charge : $p->price,
                'note' => mb_substr("Passport #{$p->entry_no} {$p->passport_name}".($p->company ? " · {$p->company}" : ''), 0, 500),
                'status' => 'approved',
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]));
    }
};
