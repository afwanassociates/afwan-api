<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Edit requests for approved cash entries (user, 2026-12-06): the accounts team asks, the
 * super admin allows it, the team saves the corrected entry here as a draft (changes), and
 * the super admin approves the draft, which then replaces the entry. Until then the approved
 * entry keeps counting as it is. Additive: one new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_edit_requests', function (Blueprint $table) {
            $table->id();
            $table->morphs('entry');
            $table->string('status', 20)->index();
            $table->text('reason');
            $table->foreignId('requested_by')->constrained('users');
            $table->timestamp('requested_at');
            $table->foreignId('granted_by')->nullable()->constrained('users');
            $table->timestamp('granted_at')->nullable();
            $table->json('changes')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            // The super admin sent the draft back to be fixed (it stays allowed).
            $table->text('return_reason')->nullable();
            // Approved (the draft applied) or declined (closed, nothing changed).
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->text('decline_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_edit_requests');
    }
};
