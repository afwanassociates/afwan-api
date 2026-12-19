<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Our company's bank accounts (user, 2026-12-14), kept by the accounts head. A bank payment says
 * which one the money left from, a bank receipt which one it came into. The other side's bank
 * stays in the bank_* fields (a payment: the receiver's; a receipt: the sender's).
 *
 * Additive only: a new table and a nullable column on cash_payments and cash_receipts (older
 * bank entries have none).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('bank_name', 150);
            $table->string('branch', 150);
            $table->string('account_name', 150);
            $table->string('account_number', 30)->unique();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        foreach (['cash_payments', 'cash_receipts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('company_bank_account_id')->nullable()->after('payment_method')
                    ->constrained('company_bank_accounts')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['cash_payments', 'cash_receipts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('company_bank_account_id');
            });
        }
        Schema::dropIfExists('company_bank_accounts');
    }
};
