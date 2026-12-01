<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('make', 50)->nullable()->change();
            $table->string('model', 50)->nullable()->change();
            $table->smallInteger('year')->nullable()->change();
            $table->string('colour', 30)->nullable()->change();
            $table->string('plate_number', 20)->nullable()->change();
            $table->string('plate_normalized', 20)->nullable()->change();
            $table->unsignedTinyInteger('seats')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->string('make', 50)->nullable(false)->change();
            $table->string('model', 50)->nullable(false)->change();
            $table->smallInteger('year')->nullable(false)->change();
            $table->string('colour', 30)->nullable(false)->change();
            $table->string('plate_number', 20)->nullable(false)->change();
            $table->string('plate_normalized', 20)->nullable(false)->change();
            $table->unsignedTinyInteger('seats')->nullable(false)->change();
        });
    }
};
