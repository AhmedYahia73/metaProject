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
        Schema::table('clients', function (Blueprint $table) {
            $table->boolean('has_valid_whatsapp')->default(true)->after('whats_number');
            $table->string('whatsapp_invalid_reason')->nullable()->after('has_valid_whatsapp');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['has_valid_whatsapp', 'whatsapp_invalid_reason']);
        });
    }
};
