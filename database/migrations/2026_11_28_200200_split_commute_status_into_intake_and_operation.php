<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array STOP_REASONS = ['licence_expired', 'vehicle_suspended', 'driver_suspended', 'account_suspended', 'by_staff', 'gender_review'];

    public function up(): void
    {
        Schema::table('commute_offers', function (Blueprint $table) {
            $table->string('status', 24)->default('draft')->change();
            $table->string('intake', 24)->default('open')->after('status');
            $table->string('operation', 16)->default('running')->after('intake');
            $table->string('operation_reason', 32)->nullable()->after('operation');
            $table->date('paused_from')->nullable()->after('operation_reason');
            $table->index(['status', 'intake', 'operation'], 'commute_offers_state_index');
        });

        DB::table('commute_offers')->where('status', 'published')->update(['status' => 'active']);

        DB::table('commute_offers')->where('status', 'paused')->where('paused_reason', 'by_driver')->update([
            'status' => 'active',
            'operation' => 'paused',
            'paused_from' => DB::raw('DATE(COALESCE(paused_at, updated_at))'),
        ]);

        DB::table('commute_offers')->where('status', 'paused')->where('paused_reason', 'commission_unpaid')->update([
            'status' => 'active',
            'intake' => 'paused_for_fee',
            'operation' => 'stopped',
            'operation_reason' => 'debt_unpaid',
        ]);

        DB::table('commute_offers')->where('status', 'paused')->whereIn('paused_reason', self::STOP_REASONS)->update([
            'status' => 'active',
            'operation' => 'stopped',
            'operation_reason' => DB::raw('paused_reason'),
        ]);

        DB::table('commute_offers')->where('status', 'paused')->update([
            'status' => 'active',
            'operation' => 'stopped',
            'operation_reason' => 'by_staff',
        ]);

        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dropColumn('paused_reason');
        });
    }

    public function down(): void
    {
        Schema::table('commute_offers', function (Blueprint $table) {
            $table->string('paused_reason', 32)->nullable()->after('status');
        });

        DB::table('commute_offers')->where('operation', 'paused')->update(['status' => 'paused', 'paused_reason' => 'by_driver']);
        DB::table('commute_offers')->where('operation', 'stopped')->where('operation_reason', 'debt_unpaid')->update(['status' => 'paused', 'paused_reason' => 'commission_unpaid']);
        DB::table('commute_offers')->where('operation', 'stopped')->where('operation_reason', '!=', 'debt_unpaid')->update(['status' => 'paused', 'paused_reason' => DB::raw('operation_reason')]);
        DB::table('commute_offers')->where('status', 'active')->update(['status' => 'published']);
        DB::table('commute_offers')->where('status', 'awaiting_verification')->update(['status' => 'draft']);

        Schema::table('commute_offers', function (Blueprint $table) {
            $table->dropIndex('commute_offers_state_index');
            $table->dropColumn(['intake', 'operation', 'operation_reason', 'paused_from']);
            $table->string('status', 20)->default('draft')->change();
        });
    }
};
