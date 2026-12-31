<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_advertisement', function (Blueprint $table) {
            $table->string('market_channel', 255)->comment('应用市场渠道，多个渠道以逗号分隔')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('app_advertisement')->whereRaw('LENGTH(market_channel) > 32')->exists()) {
            throw new RuntimeException('存在超过原字段长度的广告渠道配置，无法缩短字段');
        }

        Schema::table('app_advertisement', function (Blueprint $table) {
            $table->string('market_channel', 32)->change();
        });
    }
};
