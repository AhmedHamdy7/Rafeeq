<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seat_requests', function (Blueprint $table): void {
            $table->json('route_impact')->nullable();
            $table->timestamp('route_impact_due_at')->nullable();
            $table->unsignedInteger('route_impact_revision')->default(0);
            $table->index(['status', 'route_impact_due_at'], 'seat_requests_route_impact_due_index');
        });
    }

    public function down(): void
    {
        Schema::table('seat_requests', function (Blueprint $table): void {
            $table->dropIndex('seat_requests_route_impact_due_index');
            $table->dropColumn(['route_impact', 'route_impact_due_at', 'route_impact_revision']);
        });
    }
};
