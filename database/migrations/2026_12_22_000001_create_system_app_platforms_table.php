<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $fields = [
            'push_channel', 'uPush_app_key', 'uPush_app_secret', 'jPush_app_key', 'jPush_app_secret',
            'umeng_app_key', 'umeng_app_secret', 'topon_app_id', 'topon_app_key',
            'pangolin_app_id', 'pangolin_app_key', 'gromore_app_id', 'gromore_app_key',
            'youlianghui_app_id', 'youlianghui_app_key', 'splash_ad_code', 'interstitial_ad_code',
            'native_ad_code', 'banner_ad_code', 'draw_ad_code',
        ];
        if (!Schema::hasTable('system_app_platforms')) {
            Schema::create('system_app_platforms', function (Blueprint $table) use ($fields) {
                $table->id();
                $table->unsignedInteger('app_id');
                $table->string('platform', 32);
                $table->string('package_name')->index();
                $table->boolean('is_enable')->default(true);
                $table->boolean('ad_switch')->default(false);
                foreach ($fields as $field) {
                    $table->string($field)->default('');
                }
                $table->unsignedInteger('create_time');
                $table->unsignedInteger('update_time');
                $table->unique(['app_id', 'platform']);
                $table->index(['platform', 'app_id']);
            });
        }

        // 仅补缺失记录。应用级启停和软删除仍由主表控制，平台开关独立。
        $columns = ['platform', 'package_name', 'ad_switch', ...$fields, 'create_time', 'update_time'];
        DB::transaction(function () use ($columns) {
            $source = DB::table('system_apps as a')->where('a.is_del', 0)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('system_app_platforms as p')
                    ->whereColumn('p.app_id', 'a.id')->whereColumn('p.platform', 'a.platform'))
                ->select(['a.id', ...$columns])->lockForUpdate()->get();
            foreach ($source as $app) {
                $row = (array) $app;
                $row['app_id'] = $row['id'];
                unset($row['id']);
                DB::table('system_app_platforms')->insert($row);
            }
        });
    }

    public function down(): void
    {
        // 旧表无法保存第二个平台。回退代码时保留扩展表，禁止误删平台配置。
        throw new RuntimeException('请回退应用代码并保留 system_app_platforms，避免丢失新增平台。');
    }
};
