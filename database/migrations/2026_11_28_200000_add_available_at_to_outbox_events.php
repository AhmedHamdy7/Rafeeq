<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->dateTime('available_at')->nullable()->after('occurred_at');
            $table->index(['published_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table) {
            $table->dropIndex(['published_at', 'available_at']);
            $table->dropColumn('available_at');
        });
    }
};
