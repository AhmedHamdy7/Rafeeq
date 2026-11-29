<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Support chat: a member writes from the app, staff answer from the dashboard.
 *
 * - `support_conversations` one per member at a time while open; a closed one stays as history
 *   and the member's next message opens a new one.
 * - `support_messages`     `sender` is member | staff | system (the out-of-hours auto-reply).
 *                          `read_at` is when the OTHER side read it.
 * - `support_canned_replies` saved answers staff pick from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 10)->default('open'); // open | closed
            $table->foreignUlid('assigned_admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->dateTime('last_message_at')->nullable();
            // The newest member message staff have not read yet — drives the unread badge.
            $table->dateTime('staff_unread_since')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->foreignUlid('closed_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'last_message_at']);
            $table->index('staff_unread_since');
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $table->string('sender', 10); // member | staff | system
            $table->foreignUlid('admin_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('body');
            $table->dateTime('read_at')->nullable();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at']);
        });

        Schema::create('support_canned_replies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 80);
            $table->text('body');
            $table->foreignUlid('created_by')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_canned_replies');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
    }
};
