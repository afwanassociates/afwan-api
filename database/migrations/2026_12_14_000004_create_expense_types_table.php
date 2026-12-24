<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Expense types (user, 2026-12-14): what an expense was spent on, kept as a list the accounts
 * head adds to (they were fixed in the code). Payments and owner loan bills keep storing the
 * type's key in expense_category; the eleven types so far keep their keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_types', function (Blueprint $table) {
            $table->id();
            // Stored on payments and bills (expense_category); never changes.
            $table->string('key', 30)->unique();
            $table->string('label', 100)->unique();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $now = now();
        $types = [
            'office_rent' => 'Office rent',
            'utility_bill' => 'Utility bill (electricity, water, gas)',
            'internet_phone' => 'Internet & mobile bill',
            'salary' => 'Salary & wages',
            'tea_entertainment' => 'Tea & entertainment',
            'transport' => 'Transport & conveyance',
            'stationery' => 'Stationery & printing',
            'repair' => 'Repair & maintenance',
            'government_fee' => 'Government & embassy fees',
            'courier' => 'Courier & postage',
            'other' => 'Other',
        ];
        $order = 0;
        DB::table('expense_types')->insert(array_map(function (string $key, string $label) use (&$order, $now) {
            return ['key' => $key, 'label' => $label, 'is_active' => true, 'sort_order' => ($order += 10), 'created_at' => $now, 'updated_at' => $now];
        }, array_keys($types), $types));
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_types');
    }
};
