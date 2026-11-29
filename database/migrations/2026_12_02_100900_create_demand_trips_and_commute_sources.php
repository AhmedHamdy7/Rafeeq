<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demand_trips', function (Blueprint $table) {
            $table->string('cluster_key', 40)->primary();
            $table->char('origin_geohash', 6);
            $table->string('origin_label', 150)->nullable();
            $table->decimal('origin_lat', 10, 7);
            $table->decimal('origin_lng', 10, 7);
            $table->string('dest_label', 150)->nullable();
            $table->decimal('dest_lat', 10, 7);
            $table->decimal('dest_lng', 10, 7);
            $table->ulid('dest_place_id')->nullable();
            $table->unsignedTinyInteger('days_mask');
            $table->time('arrive_by');
            $table->time('way_back_leave')->nullable();
            $table->unsignedInteger('riders');
            $table->unsignedInteger('way_back_riders')->default(0);
            $table->json('pickups');
            $table->json('demand_ids');
            $table->json('way_back_demand_ids');
            $table->dateTime('refreshed_at');

            $table->index(['riders', 'cluster_key']);
            $table->index('origin_geohash');
        });

        Schema::table('commute_offers', function (Blueprint $table) {
            $table->string('source_cluster_key', 40)->nullable()->after('return_of_commute_id');
            $table->json('source_demand_ids')->nullable()->after('source_cluster_key');
            $table->dateTime('riders_told_at')->nullable()->after('source_demand_ids');
            $table->index('source_cluster_key');
        });
    }

    public function down(): void
    {
        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dropIndex(['source_cluster_key']);
            $table->dropColumn(['source_cluster_key', 'source_demand_ids', 'riders_told_at']);
        });

        Schema::dropIfExists('demand_trips');
    }
};
