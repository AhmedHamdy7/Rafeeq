<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->dateTime('last_message_at')->nullable();
            $table->dateTime('staff_read_at')->nullable();
            $table->timestamps();

            $table->index('last_message_at');
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('support_conversation_id')->constrained('support_conversations')->cascadeOnDelete();
            $table->string('author', 10);
            $table->foreignUlid('admin_user_id')->nullable()->constrained('admin_users')->nullOnDelete();
            $table->text('body')->nullable();
            $table->string('image_path', 255)->nullable();
            $table->string('context', 120)->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();

            $table->index(['support_conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_conversations');
    }
};
