<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Estimated road route between two consecutive recorded GPS points that no confident road match
 * covers (tracking gaps, sparse or noisy points). Derived and rebuildable, like
 * gps_route_matches. geometry is a list of [latitude, longitude]; null, with a reason, when no
 * plausible road route exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gps_route_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_representative_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->string('provider', 30);
            $table->unsignedInteger('distance_meters')->nullable();
            $table->string('reason', 60)->nullable();
            $table->longText('geometry')->nullable();
            $table->timestamp('routed_at');

            $table->unique(['sales_representative_id', 'started_at']);
            $table->index(['sales_representative_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_route_links');
    }
};
