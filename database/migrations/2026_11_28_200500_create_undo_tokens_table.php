<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('undo_tokens', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('token', 64)->unique();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('action', 60);
            $table->json('payload_json');
            $table->dateTime('until');
            $table->dateTime('undone_at')->nullable();
            $table->dateTime('created_at');

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('undo_tokens');
    }
};
