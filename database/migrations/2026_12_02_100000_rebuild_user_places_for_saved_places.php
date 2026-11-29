<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('user_places');

        Schema::create('user_places', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('name', 60);
            $table->string('label', 150)->nullable();
            $table->string('area_label', 120)->nullable();
            $table->foreignUlid('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->timestamps();

            $table->index(['user_id', 'kind']);
        });

        DB::statement("ALTER TABLE user_places ADD COLUMN kind_slot VARCHAR(10) GENERATED ALWAYS AS (IF(kind IN ('home', 'work'), kind, NULL)) STORED");
        DB::statement('CREATE UNIQUE INDEX user_places_user_kind_slot_unique ON user_places (user_id, kind_slot)');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_places');

        Schema::create('user_places', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('label', 20);
            $table->string('display_name', 150)->nullable();
            $table->foreignUlid('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->geography('point', subtype: 'point', srid: 4326);
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->string('address', 255)->nullable();
            $table->boolean('is_default_origin')->default(false);
            $table->unsignedTinyInteger('blur_radius_meters')->default(200);
            $table->timestamps();

            $table->index('user_id');
            $table->index('place_id');
        });
    }
};
