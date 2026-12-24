<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An optional copy of an expense's bill (user, 2026-12-24): a JPG, PNG or
     * PDF on the private disk, like an owner loan bill's copy.
     */
    public function up(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->string('bill_copy_path')->nullable()->after('bill_no');
            $table->string('bill_copy_original_name')->nullable()->after('bill_copy_path');
            $table->string('bill_copy_mime', 50)->nullable()->after('bill_copy_original_name');
            $table->unsignedInteger('bill_copy_size')->nullable()->after('bill_copy_mime');
        });
    }

    public function down(): void
    {
        Schema::table('cash_payments', function (Blueprint $table) {
            $table->dropColumn(['bill_copy_path', 'bill_copy_original_name', 'bill_copy_mime', 'bill_copy_size']);
        });
    }
};
