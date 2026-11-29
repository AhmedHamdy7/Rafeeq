<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notification campaigns (the dashboard's Campaigns page), sent by `campaigns:run`.
 *
 * - `kind`     once (at `scheduled_for`) | recurring (`days_mask` + `send_time`, Cairo) |
 *              trigger (members matching `trigger` after `trigger_days`, once each)
 * - `purpose`  service (follows the member's trip-notification switch, on by default) |
 *              marketing (follows the marketing switch, OFF until the member turns it on)
 * - `campaign_deliveries` one row per member per run, unique — the guarantee that nobody gets
 *   the same run twice, and what the sent / read numbers are counted from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaigns', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('kind', 10);
            $table->string('purpose', 10)->default('service');
            $table->string('audience', 20)->default('everyone');
            $table->string('trigger', 40)->nullable();
            $table->unsignedSmallInteger('trigger_days')->nullable();
            $table->dateTime('scheduled_for')->nullable();
            $table->unsignedTinyInteger('days_mask')->nullable();
            $table->string('send_time', 5)->nullable();
            $table->string('title_ar', 120);
            $table->string('title_en', 120);
            $table->text('body_ar');
            $table->text('body_en');
            $table->string('link', 40)->nullable();
            $table->boolean('push')->default(true);
            $table->boolean('active')->default(true);
            $table->dateTime('last_run_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->unsignedInteger('sent_count')->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'kind']);
        });

        Schema::create('campaign_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('campaign_id')->constrained('campaigns')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            // once | YYYY-MM-DD (a recurring run) | trigger
            $table->string('run_key', 20);
            $table->ulid('notification_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['campaign_id', 'user_id', 'run_key']);
            $table->index('notification_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_deliveries');
        Schema::dropIfExists('campaigns');
    }
};
