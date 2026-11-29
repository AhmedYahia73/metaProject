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
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('sales_id')->nullable()->after('role')->constrained('sales')->nullOnDelete();
            $table->string('owner_name')->nullable()->after('sales_id');
            $table->string('owner_phone')->nullable()->after('owner_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_id');
            $table->dropColumn(['owner_name', 'owner_phone']);
        });
    }
};
