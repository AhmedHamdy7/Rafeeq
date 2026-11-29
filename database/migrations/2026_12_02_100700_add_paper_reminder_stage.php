<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['user_verifications', 'vehicle_documents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedSmallInteger('expiry_warned_days')->nullable()->after('expiry_warned_for');
            });
        }
    }

    public function down(): void
    {
        foreach (['user_verifications', 'vehicle_documents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('expiry_warned_days');
            });
        }
    }
};
