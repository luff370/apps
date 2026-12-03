<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('umeng_user_uuids') && !Schema::hasTable('umeng_client_devices')) {
            Schema::rename('umeng_user_uuids', 'umeng_client_devices');
        }
        if (Schema::hasTable('umeng_user_activity') && !Schema::hasTable('umeng_client_activity')) {
            Schema::rename('umeng_user_activity', 'umeng_client_activity');
        }

        if (Schema::hasTable('umeng_daily_stats')) {
            return;
        }

        Schema::create('umeng_daily_stats', function (Blueprint $table) {
            $table->id();
            $table->date('stat_date');
            $table->unsignedInteger('app_id');
            // 空字符串是应用合计，来自新增/活跃趋势接口，不能把渠道行加总代替。
            $table->string('market_channel', 128)->default('');
            $table->unsignedInteger('new_users')->default(0);
            $table->unsignedInteger('active_users')->default(0);
            $table->unsignedInteger('launches')->default(0);
            $table->unsignedInteger('total_users')->default(0);
            $table->timestamp('synced_at')->nullable();

            $table->unique(['stat_date', 'app_id', 'market_channel'], 'umeng_daily_stats_day_app_channel');
            $table->index(['app_id', 'stat_date'], 'umeng_daily_stats_app_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('umeng_daily_stats');

        if (Schema::hasTable('umeng_client_devices') && !Schema::hasTable('umeng_user_uuids')) {
            Schema::rename('umeng_client_devices', 'umeng_user_uuids');
        }
        if (Schema::hasTable('umeng_client_activity') && !Schema::hasTable('umeng_user_activity')) {
            Schema::rename('umeng_client_activity', 'umeng_user_activity');
        }
    }
};
