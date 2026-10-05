<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recount requests: raised automatically when a count is outside the
 * tolerance, or by a reviewer. Records why, by how much, and who should do
 * it (the earlier counters may not, when a second counter is required).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_recounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('line_id')->constrained('plg_cycle_counts_lines')->cascadeOnDelete();
            $table->unsignedTinyInteger('round');
            $table->string('trigger', 16);
            $table->integer('variance');
            $table->decimal('variance_percent', 12, 2)->nullable();
            $table->decimal('variance_value', 15, 2)->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['line_id', 'round'], 'plg_cc_recounts_line_round_unique');
            $table->index(['organization_id', 'status'], 'plg_cc_recounts_org_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_recounts');
    }
};
