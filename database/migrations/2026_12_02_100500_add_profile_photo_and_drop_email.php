<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path', 255)->nullable()->after('profile_photo_path');
            $table->string('photo_status', 20)->nullable()->after('photo_path');
            $table->string('photo_rejection_reason', 255)->nullable()->after('photo_status');
            $table->dateTime('photo_submitted_at')->nullable()->after('photo_rejection_reason');
            $table->dateTime('photo_checked_at')->nullable()->after('photo_submitted_at');
            $table->index(['photo_status', 'photo_submitted_at']);
            $table->dropColumn(['email', 'email_verified_at']);
        });

        Schema::create('phone_changes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('phone_e164', 20);
            $table->foreignUlid('otp_challenge_id')->constrained('otp_challenges')->cascadeOnDelete();
            $table->dateTime('expires_at');
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_changes');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['photo_status', 'photo_submitted_at']);
            $table->dropColumn(['photo_path', 'photo_status', 'photo_rejection_reason', 'photo_submitted_at', 'photo_checked_at']);
            $table->string('email', 150)->nullable();
            $table->timestamp('email_verified_at')->nullable();
        });
    }
};
