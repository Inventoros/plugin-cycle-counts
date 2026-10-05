<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Counting teams: a count can be assigned to a person or to a team, and
 * every member of the team sees it in their "My counts" queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 80);
            $table->timestamps();

            $table->unique(['organization_id', 'name'], 'plg_cc_teams_org_name_unique');
        });

        Schema::create('plg_cycle_counts_team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('team_id')->constrained('plg_cycle_counts_teams')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'user_id'], 'plg_cc_team_members_unique');
            $table->index(['organization_id', 'user_id'], 'plg_cc_team_members_org_user_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_team_members');
        Schema::dropIfExists('plg_cycle_counts_teams');
    }
};
