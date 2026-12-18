<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Road-matched geometry for stretches of recorded GPS points. gps_locations stays the only
 * authoritative record; a row here is a derived, rebuildable visualisation of the points
 * between started_at and ended_at. geometry is a JSON list of polylines, each a list of
 * [latitude, longitude]; null when the stretch could not be matched confidently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gps_route_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_representative_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->unsignedInteger('point_count');
            $table->unsignedInteger('matched_point_count')->default(0);
            $table->string('status', 12);
            $table->string('provider', 30);
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('reason', 60)->nullable();
            $table->longText('geometry')->nullable();
            $table->timestamp('matched_at');

            $table->unique(['sales_representative_id', 'started_at']);
            $table->index(['sales_representative_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gps_route_matches');
    }
};
