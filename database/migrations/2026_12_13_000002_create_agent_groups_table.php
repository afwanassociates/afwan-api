<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Processing agent groups (user, 2026-12-13): each "Assign processing agent to many passports"
 * send makes one numbered group (Group 1, Group 2, …) with a printable medical list.
 *
 * Additive only: a new table and a nullable column on passport_agent_assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_groups', function (Blueprint $table) {
            $table->id();
            // 1, 2, 3, … in the order the groups are sent; never reused.
            $table->unsignedInteger('group_no')->unique();
            $table->foreignId('recruitment_agent_id')->constrained('recruitment_agents')->restrictOnDelete();
            // The date the passports went to the agent.
            $table->date('assigned_date');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('passport_agent_assignments', function (Blueprint $table) {
            $table->foreignId('agent_group_id')->nullable()->after('recruitment_agent_id')
                ->constrained('agent_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('passport_agent_assignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('agent_group_id');
        });
        Schema::dropIfExists('agent_groups');
    }
};
