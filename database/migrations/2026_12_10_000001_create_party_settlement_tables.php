<?php

use App\Support\StepCharges;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settling a party's passports (user, 2026-12-10):
 *
 * - payment_moves / payment_move_lines: money already received moved between one party's
 *   passports (no cash moves). A line is + (moved in) or - (moved out); a move's lines add up
 *   to 0. It counts once approved. A move made inside a clearance (clearance_id) is approved
 *   with it.
 * - step_rates: a reference's passport step payment (user, 2026-12-10; apart from its party
 *   rate, the same for all its companies): each step done adds its amount to what the
 *   reference owes now; Flight takes the rest of each passport's price. A returned passport owes the steps it had
 *   done (passport_entries.return_charge, locked when it is returned; return_step).
 * - cash_payment_passports: the returned passports a refund pays back, with how much each.
 * - clearances / clearance_passports: a party's paid passports (done, or returned and settled)
 *   declared fully settled; passport_entries.clearance_id marks the approved clearance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clearances', function (Blueprint $table) {
            $table->id();
            $table->string('clearance_no', 20)->unique();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->date('date');
            // What the cleared passports cost in all (price, or the return charge).
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->string('return_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->unique(['year', 'sequence']);
        });

        Schema::create('clearance_passports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clearance_id')->constrained('clearances')->cascadeOnDelete();
            $table->foreignId('passport_entry_id')->constrained('passport_entries')->restrictOnDelete();
            // done (the step reached) or returned (at a step); kept as words for the letter.
            $table->string('kind', 10);
            $table->string('stage_label', 100)->nullable();
            // As at approval (refreshed then): price or return charge, paid, refunded.
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('paid', 15, 2)->default(0);
            $table->decimal('refunded', 15, 2)->default(0);
            $table->unique(['clearance_id', 'passport_entry_id']);
            $table->index('passport_entry_id');
        });

        Schema::create('payment_moves', function (Blueprint $table) {
            $table->id();
            $table->string('move_no', 20)->unique();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->foreignId('party_id')->constrained('parties')->restrictOnDelete();
            $table->foreignId('clearance_id')->nullable()->constrained('clearances')->cascadeOnDelete();
            $table->date('date');
            // How much moved (the lines moving in, added up).
            $table->decimal('amount', 15, 2);
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('returned_at')->nullable();
            $table->string('return_reason', 500)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->unique(['year', 'sequence']);
        });

        Schema::create('payment_move_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_move_id')->constrained('payment_moves')->cascadeOnDelete();
            $table->foreignId('passport_entry_id')->constrained('passport_entries')->restrictOnDelete();
            // + moved in, - moved out.
            $table->decimal('amount', 15, 2);
            $table->unique(['payment_move_id', 'passport_entry_id']);
            $table->index('passport_entry_id');
        });

        Schema::create('step_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('party_id')->unique()->constrained('parties')->cascadeOnDelete();
            $table->decimal('fit_amount', 15, 2)->default(0);
            $table->decimal('calling_amount', 15, 2)->default(0);
            $table->decimal('visa_amount', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('cash_payment_passports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_payment_id')->constrained('cash_payments')->cascadeOnDelete();
            $table->foreignId('passport_entry_id')->constrained('passport_entries')->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->unique(['cash_payment_id', 'passport_entry_id']);
            $table->index('passport_entry_id');
        });

        Schema::table('passport_entries', function (Blueprint $table) {
            // A returned passport's cost (null: not returned, or returned before this existed: 0).
            $table->decimal('return_charge', 15, 2)->nullable()->after('price_source');
            $table->string('return_step', 30)->nullable()->after('return_charge');
            $table->foreignId('clearance_id')->nullable()->after('return_step')->constrained('clearances')->nullOnDelete();
        });

        // Passports returned before: the step they had done (their charge stays 0 until the
        // accounts head sets step amounts with "also change passports already returned").
        $charges = app(StepCharges::class);
        DB::table('passport_entries as p')
            ->join('passport_returns as r', 'r.id', '=', 'p.current_return_id')
            ->select('p.id', 'r.stage', 'r.stage_status')
            ->orderBy('p.id')
            ->each(fn (object $row) => DB::table('passport_entries')->where('id', $row->id)
                ->update(['return_step' => $charges->reached($row->stage, $row->stage_status)]));
    }

    public function down(): void
    {
        Schema::table('passport_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('clearance_id');
            $table->dropColumn(['return_charge', 'return_step']);
        });
        Schema::dropIfExists('cash_payment_passports');
        Schema::dropIfExists('step_rates');
        Schema::dropIfExists('payment_move_lines');
        Schema::dropIfExists('payment_moves');
        Schema::dropIfExists('clearance_passports');
        Schema::dropIfExists('clearances');
    }
};
