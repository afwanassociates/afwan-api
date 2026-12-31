<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Final medical groups (user, 2026-12-27): saving the medical slip date of ticked passports
 * makes a final group (Bangladesh_One_Final_1, …), numbered per agent on its own; groups made
 * when passports go to the agent are not final. assigned_date of a final group is the medical
 * slip date. Existing groups stay not final. Deleted groups are soft deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_groups', function (Blueprint $table) {
            $table->boolean('is_final')->default(false)->after('group_no');
            // A not-final group with nothing left with the agent is deleted: kept out of sight so
            // its number and name are never given again.
            $table->softDeletes();
        });
        Schema::table('agent_groups', function (Blueprint $table) {
            // Added first: it also serves the agent's foreign key once the pair is dropped.
            $table->unique(['recruitment_agent_id', 'is_final', 'group_no']);
            $table->dropUnique(['recruitment_agent_id', 'group_no']);
        });
    }

    public function down(): void
    {
        Schema::table('agent_groups', function (Blueprint $table) {
            $table->unique(['recruitment_agent_id', 'group_no']);
            $table->dropUnique(['recruitment_agent_id', 'is_final', 'group_no']);
        });
        Schema::table('agent_groups', function (Blueprint $table) {
            $table->dropColumn(['is_final', 'deleted_at']);
        });
    }
};
