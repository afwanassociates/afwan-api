<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Permissions (the super admin): which role may open which page.
 * A row only exists where the super admin changed a role's access; without a row the
 * default from App\Support\Permissions applies, so an empty table changes nothing.
 * permission_changes keeps every change (who, when, what).
 *
 * Additive only: two new tables, no existing row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('role', 30);
            $table->string('permission', 60);
            $table->boolean('allowed');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['role', 'permission']);
        });

        Schema::create('permission_changes', function (Blueprint $table) {
            $table->id();
            $table->string('role', 30);
            $table->string('permission', 60);
            // null: back to the default (Reset to defaults).
            $table->boolean('allowed')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_changes');
        Schema::dropIfExists('role_permissions');
    }
};
