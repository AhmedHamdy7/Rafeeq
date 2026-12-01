<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reliability_events', function (Blueprint $table): void {
            $table->json('details')->nullable()->after('cancel_reason');
        });
    }

    public function down(): void
    {
        Schema::table('reliability_events', function (Blueprint $table): void {
            $table->dropColumn('details');
        });
    }
};
