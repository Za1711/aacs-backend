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
        Schema::table('node_battery_statuses', function (Blueprint $table) {
            $table->boolean('is_low_latched')->default(false)->after('received_at');
            $table->boolean('battery_warning_sent')->default(false)->after('is_low_latched');
            $table->boolean('battery_low_sent')->default(false)->after('battery_warning_sent');
            $table->timestamp('warning_notified_at')->nullable()->after('battery_low_sent');
            $table->timestamp('low_notified_at')->nullable()->after('warning_notified_at');
            $table->timestamp('last_recovery_at')->nullable()->after('low_notified_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('node_battery_statuses', function (Blueprint $table) {
            $table->dropColumn([
                'is_low_latched',
                'battery_warning_sent',
                'battery_low_sent',
                'warning_notified_at',
                'low_notified_at',
                'last_recovery_at',
            ]);
        });
    }
};
