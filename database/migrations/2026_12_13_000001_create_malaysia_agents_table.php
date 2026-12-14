<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Malaysia agents (user, 2026-12-13): a list the accounts team keeps, paid by cash payments
 * like recruitment agents (payee_type malaysia_agent, part payments, no rate, no passports).
 *
 * Additive: a new table, a new nullable column on cash_payments, and cash_payments.payment_type
 * widened from 20 to 30 characters ("malaysia_agent_payment" is 22); no row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('malaysia_agents', function (Blueprint $table) {
            $table->id();
            // MA-001, MA-002, … given once, never edited.
            $table->string('code', 20)->unique();
            $table->string('name', 150);
            $table->string('phone', 20)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('cash_payments', function (Blueprint $table) {
            $table->foreignId('malaysia_agent_id')->nullable()->after('recruitment_agent_id')
                ->constrained('malaysia_agents')->restrictOnDelete();
            $table->string('payment_type', 30)->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('malaysia_agent_id');
            $table->string('payment_type', 20)->change();
        });
        Schema::dropIfExists('malaysia_agents');
    }
};
