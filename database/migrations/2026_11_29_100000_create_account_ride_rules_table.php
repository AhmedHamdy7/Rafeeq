<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_ride_rules', function (Blueprint $table) {
            $table->foreignUlid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->boolean('women_only')->default(false);
            $table->boolean('no_smoking')->default(false);
            $table->boolean('ac_on')->default(false);
            $table->boolean('quiet')->default(false);
            $table->boolean('small_bags')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_ride_rules');
    }
};
