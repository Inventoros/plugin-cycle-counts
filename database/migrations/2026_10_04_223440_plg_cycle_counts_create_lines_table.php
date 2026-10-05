<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is counted: a product at a bin (or the product as a whole when it has
 * no bins), with the quantity the records expected when counting began.
 *
 * Core audit items are per product; a line is per product AND bin, so a
 * count can say which shelf was wrong. On approval the lines roll up into
 * the core audit item counts, and each bin's difference is booked on that
 * bin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plg_cycle_counts_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('count_id')->constrained('plg_cycle_counts_counts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('product_locations')->nullOnDelete();
            $table->boolean('binned')->default(false);
            $table->integer('expected_quantity');
            $table->integer('counted_quantity')->nullable();
            $table->string('status', 24);
            $table->unsignedTinyInteger('round')->default(1);
            $table->foreignId('first_counter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('last_counter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $table->foreignId('reason_id')->nullable()->constrained('plg_cycle_counts_reasons')->nullOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['count_id', 'status'], 'plg_cc_lines_count_status_idx');
            $table->index(['organization_id', 'product_id'], 'plg_cc_lines_org_product_idx');
            $table->index(['organization_id', 'location_id'], 'plg_cc_lines_org_location_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plg_cycle_counts_lines');
    }
};
