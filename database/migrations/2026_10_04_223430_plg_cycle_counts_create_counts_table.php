<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per cycle count. Every count IS a core stock audit
 * (stock_audit_id): this row only adds what core has no place for, namely
 * who counts it and by when, whether it is blind, its recount tolerance and
 * where it is in the review and approval steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('stock_audit_id')->constrained('stock_audits')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->foreignId('location_id')->nullable()->constrained('product_locations')->nullOnDelete();
            $table->boolean('blind')->default(true);
            $table->string('status', 24);
            $table->foreignId('assignee_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assignee_team_id')->nullable()->constrained('plg_cycle_counts_teams')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->decimal('tolerance_percent', 6, 2)->default(0);
            $table->decimal('tolerance_value', 15, 2)->nullable();
            $table->boolean('require_second_counter')->default(true);
            $table->unsignedTinyInteger('max_recounts')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 1000)->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('adjustments_posted')->default(0);
            $table->timestamps();

            $table->unique('stock_audit_id', 'plg_cc_counts_audit_unique');
            $table->index(['organization_id', 'status'], 'plg_cc_counts_org_status_idx');
            $table->index(['organization_id', 'assignee_user_id'], 'plg_cc_counts_org_assignee_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_counts');
    }
};
