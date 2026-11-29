<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('popular_destinations', function (Blueprint $table) {
            $table->id();
            $table->char('origin_geohash', 6);
            $table->foreignUlid('place_id')->constrained('places')->cascadeOnDelete();
            $table->unsignedInteger('ride_count');
            $table->timestamp('refreshed_at');

            $table->unique(['origin_geohash', 'place_id']);
            $table->index('refreshed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('popular_destinations');
    }
};
