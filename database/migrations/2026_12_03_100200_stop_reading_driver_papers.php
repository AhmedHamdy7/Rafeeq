<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->dropColumn(['ocr_payload', 'read_at']);
            $table->renameColumn('declared_payload', 'details');
        });

        Schema::table('identity_documents', function (Blueprint $table) {
            $table->dropColumn(['ocr_payload', 'read_at']);
            $table->renameColumn('declared_payload', 'details');
        });
    }

    public function down(): void
    {
        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->renameColumn('details', 'declared_payload');
        });

        Schema::table('vehicle_documents', function (Blueprint $table) {
            $table->text('ocr_payload')->nullable()->after('file_hash');
            $table->timestamp('read_at')->nullable()->after('declared_payload');
        });

        Schema::table('identity_documents', function (Blueprint $table) {
            $table->renameColumn('details', 'declared_payload');
        });

        Schema::table('identity_documents', function (Blueprint $table) {
            $table->text('ocr_payload')->nullable()->after('size_bytes');
            $table->timestamp('read_at')->nullable()->after('declared_payload');
        });
    }
};
