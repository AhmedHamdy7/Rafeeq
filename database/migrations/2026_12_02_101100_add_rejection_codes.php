<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['user_verifications', 'vehicles'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('rejection_code', 20)->nullable()->after('rejection_reason');
                $table->string('rejection_side', 5)->nullable()->after('rejection_code');
            });
        }
    }

    public function down(): void
    {
        foreach (['user_verifications', 'vehicles'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['rejection_code', 'rejection_side']);
            });
        }
    }
};
