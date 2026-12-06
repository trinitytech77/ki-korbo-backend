<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('disk', 32)->default('local')->after('storage_path');
            $table->unsignedBigInteger('file_size')->nullable()->after('mime_type');
        });

        Schema::table('document_access_logs', function (Blueprint $table) {
            $table->string('user_agent', 512)->nullable()->after('ip_address');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['disk', 'file_size']);
        });

        Schema::table('document_access_logs', function (Blueprint $table) {
            $table->dropColumn('user_agent');
        });
    }
};
