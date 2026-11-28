<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_state_versions', function (Blueprint $table) {
            $table->foreignUlid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('version')->default(1);
        });

        DB::statement('INSERT INTO user_state_versions (user_id, version) SELECT id, 1 FROM users');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_state_versions');
    }
};
