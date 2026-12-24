<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data entry asks to undo a passport's approved agent; the operations head
 * approves it (the assignment becomes "removed" and the passport is back to
 * Waiting for Agent) or rejects it. Who asked, why, and who approved are kept.
 *
 * Additive only: five nullable columns, no existing row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('passport_agent_assignments', function (Blueprint $table) {
            $table->foreignId('undo_requested_by')->nullable()->after('approval_undone_at')->constrained('users')->nullOnDelete();
            $table->timestamp('undo_requested_at')->nullable()->after('undo_requested_by');
            $table->string('undo_reason', 500)->nullable()->after('undo_requested_at');
            $table->foreignId('removed_by')->nullable()->after('undo_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('removed_at')->nullable()->after('removed_by');
        });
    }

    public function down(): void
    {
        Schema::table('passport_agent_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('undo_requested_by');
            $table->dropConstrainedForeignId('removed_by');
            $table->dropColumn(['undo_requested_at', 'undo_reason', 'removed_at']);
        });
    }
};
