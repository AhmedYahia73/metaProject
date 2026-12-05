<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('packages', function (Blueprint $table) {
                $table->enum('type', ['whats', 'face', 'all', 'instagram', 'telegram', 'tiktok', 'confirmation_order'])
                    ->default('all')
                    ->change();
            });
        } else {
            DB::statement("ALTER TABLE packages MODIFY COLUMN type ENUM('whats', 'face', 'all', 'instagram', 'telegram', 'tiktok', 'confirmation_order') NOT NULL DEFAULT 'all'");
        }

        Schema::table('whats_items', function (Blueprint $table) {
            $table->integer('order_msg')->default(0)->after('t_msg_number');
            $table->date('order_start_date')->nullable()->after('t_end_date');
            $table->date('order_end_date')->nullable()->after('order_start_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whats_items', function (Blueprint $table) {
            $table->dropColumn(['order_msg', 'order_start_date', 'order_end_date']);
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE packages MODIFY COLUMN type ENUM('whats', 'face', 'all', 'instagram', 'telegram', 'tiktok') NOT NULL DEFAULT 'all'");
        }
    }
};
