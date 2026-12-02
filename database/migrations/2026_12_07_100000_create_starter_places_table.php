<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('starter_places', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('label', 120);
            $table->string('label_ar', 120)->nullable();
            $table->string('area_label', 80)->nullable();
            $table->string('area_label_ar', 80)->nullable();
            $table->decimal('lat', 10, 7);
            $table->decimal('lng', 10, 7);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->datetimes();

            $table->index(['active', 'sort_order']);
        });

        $now = now();
        $rows = [
            ['Smart Village', 'القرية الذكية', '6th of October', '٦ أكتوبر', 30.0714, 30.9716],
            ['Fifth Settlement', 'التجمع الخامس', 'New Cairo', 'القاهرة الجديدة', 30.0277, 31.4680],
            ['Cairo University', 'جامعة القاهرة', 'Giza', 'الجيزة', 30.0260, 31.2089],
            ['Downtown', 'وسط البلد', 'Cairo', 'القاهرة', 30.0444, 31.2357],
        ];

        foreach ($rows as $index => [$label, $labelAr, $area, $areaAr, $lat, $lng]) {
            DB::table('starter_places')->insert([
                'id' => strtolower((string) Str::ulid()),
                'label' => $label,
                'label_ar' => $labelAr,
                'area_label' => $area,
                'area_label_ar' => $areaAr,
                'lat' => $lat,
                'lng' => $lng,
                'sort_order' => $index + 1,
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('starter_places');
    }
};
