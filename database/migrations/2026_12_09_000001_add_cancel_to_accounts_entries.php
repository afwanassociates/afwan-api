<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelling an approved cash entry (user, 2026-12-09): the accounts team asks, the super
 * admin approves, and the entry stays on record as cancelled (status "cancelled"), out of the
 * books. A cancelled receipt's companies and passports are kept in cancelled_lines.
 *
 * Edit requests get a kind (edit or cancel) and keep what changed (applied_changes) and the
 * entry as it was (snapshot), so every approved change can be checked later.
 */
return new class extends Migration
{
    private const TABLES = ['cash_receipts', 'cash_payments', 'cash_transfers'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->foreignId('cancelled_by')->nullable()->constrained('users');
                $table->timestamp('cancelled_at')->nullable();
                $table->text('cancel_reason')->nullable();
                if ($name === 'cash_receipts') {
                    $table->json('cancelled_lines')->nullable();
                }
            });
        }

        Schema::table('entry_edit_requests', function (Blueprint $table) {
            $table->string('kind', 10)->default('edit')->after('entry_id')->index();
            $table->json('applied_changes')->nullable();
            $table->json('snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entry_edit_requests', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn(['kind', 'applied_changes', 'snapshot']);
        });

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropConstrainedForeignId('cancelled_by');
                $table->dropColumn(['cancelled_at', 'cancel_reason', ...($name === 'cash_receipts' ? ['cancelled_lines'] : [])]);
            });
        }
    }
};
