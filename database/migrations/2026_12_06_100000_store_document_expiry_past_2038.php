<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_verifications', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable()->change();
        });

        Schema::table('identity_documents', function (Blueprint $table): void {
            $table->dateTime('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_verifications', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->change();
        });

        Schema::table('identity_documents', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->change();
        });
    }
};
