<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reason codes a reviewer gives every discrepancy before a count goes to
 * approval (damaged, unrecorded receipt, misplaced, ...). Each organization
 * edits its own list; the defaults are created on first use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('label', 120);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'plg_cc_reasons_org_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_reasons');
    }
};
