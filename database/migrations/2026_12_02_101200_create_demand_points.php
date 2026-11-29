<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demand_points', function (Blueprint $table) {
            $table->id();
            $table->char('origin_geohash', 7);
            $table->ulid('place_id');
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->char('dest_geohash', 5);
            $table->decimal('dest_lat', 10, 7);
            $table->decimal('dest_lng', 10, 7);
            $table->unsignedInteger('riders');
            $table->dateTime('refreshed_at');

            $table->unique(['place_id', 'dest_geohash']);
            $table->index(['lat', 'lng']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demand_points');
    }
};
