<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each passport's own share of a receipt's company line, kept when the receipt is saved
 * (user, 2026-12-05): the line's amount is split equally over its passports, no passport
 * getting more than its due then (the rest goes to the others). Before, the share was worked
 * out on every read, by the passports' prices.
 *
 * Existing lines keep exactly the shares they showed: by price when every passport on the line
 * has one, else evenly; in cents, the last passport taking the rounding so a line adds up.
 * Additive: one new column, filled once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_receipt_passports', function (Blueprint $table) {
            $table->decimal('amount', 15, 2)->nullable()->after('passport_entry_id');
        });

        DB::table('cash_receipt_lines')->orderBy('id')->each(function (object $line) {
            $rows = DB::table('cash_receipt_passports as crp')
                ->join('passport_entries as pe', 'pe.id', '=', 'crp.passport_entry_id')
                ->where('crp.cash_receipt_line_id', $line->id)
                ->orderBy('crp.id')
                ->get(['crp.id', 'pe.price']);
            if ($rows->isEmpty()) {
                return;
            }

            $total = (int) round((float) $line->amount * 100);
            $priceSum = $rows->sum(fn (object $r) => (float) $r->price);
            $byPrice = $rows->every(fn (object $r) => $r->price !== null) && $priceSum > 0;
            $left = $total;
            foreach ($rows->values() as $i => $row) {
                $cents = $i === $rows->count() - 1
                    ? $left
                    : (int) round($byPrice ? $total * (float) $row->price / $priceSum : $total / $rows->count());
                $left -= $cents;
                DB::table('cash_receipt_passports')->where('id', $row->id)->update(['amount' => $cents / 100]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('cash_receipt_passports', function (Blueprint $table) {
            $table->dropColumn('amount');
        });
    }
};
