<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every count a person submitted for a line, round by round (round 1 is the
 * first count, 2 and on are recounts). client_id makes a resubmitted request
 * (a double tap, a retried handheld) a no-op, and one entry per round makes
 * two people racing on the same line resolve to a single count.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('line_id')->constrained('plg_cycle_counts_lines')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('round');
            $table->integer('quantity');
            $table->string('client_id', 64);
            $table->timestamps();

            $table->unique(['line_id', 'client_id'], 'plg_cc_entries_line_client_unique');
            $table->unique(['line_id', 'round'], 'plg_cc_entries_line_round_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_entries');
    }
};
