<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->text('ocr_payload')->nullable()->after('file_hash');
            $table->text('declared_payload')->nullable()->after('ocr_payload');
            $table->timestamp('read_at')->nullable()->after('declared_payload');
            $table->boolean('is_renewal')->default(false)->after('read_at');
        });

        Schema::table('identity_documents', function (Blueprint $table) {
            $table->text('declared_payload')->nullable()->after('ocr_payload');
            $table->timestamp('read_at')->nullable()->after('declared_payload');
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->dropColumn(['ocr_payload', 'declared_payload', 'read_at', 'is_renewal']);
        });

        Schema::table('identity_documents', function (Blueprint $table) {
            $table->dropColumn(['declared_payload', 'read_at']);
        });
    }
};
