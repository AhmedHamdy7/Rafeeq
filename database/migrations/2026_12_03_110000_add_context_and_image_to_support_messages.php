<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->text('body')->nullable()->change();
            $table->string('image_path', 255)->nullable()->after('body');
            $table->string('context', 120)->nullable()->after('image_path');
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropColumn(['image_path', 'context']);
        });
    }
};
