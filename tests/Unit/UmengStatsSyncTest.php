<?php

namespace Tests\Unit;

use App\Services\Statistics\UmengOpenApiClient;
use App\Services\Statistics\UmengStatsSyncService;
use App\Services\Statistics\UserStatisticsService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UmengStatsSyncTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        config()->set('umeng.api_key', '1000000');
        config()->set('umeng.api_security', 'test123');
        config()->set('umeng.request_interval', 0);
        config()->set('umeng.rate_limit_sleep', 0);
    }

    public function test_signature_matches_the_umeng_openapi_example(): void
    {
        $sign = app(UmengOpenApiClient::class)->sign(
            'param2/1/system/currentTime/1000000',
            ['b' => '2', 'a' => '1'],
            'test123'
        );

        $this->assertSame('33E54F4F7B989E3E0E912D3FBD2F1A03CA7CCE88', $sign);
    }

    public function test_sync_stores_app_totals_separately_from_channels_and_reports_read_them(): void
    {
        Schema::create('system_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('is_del')->default(0);
            $table->string('umeng_app_key')->default('');
        });
        (require database_path('migrations/2026_12_04_000001_rename_umeng_client_tables_and_create_daily_stats.php'))->up();
        DB::table('system_apps')->insert([
            'id' => 7, 'name' => '示例应用', 'is_del' => 0, 'umeng_app_key' => 'app-key-1',
        ]);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'umeng.uapp.getNewUsers')) {
                return Http::response(['newUserInfo' => [['date' => '2026-12-03', 'value' => 4]]]);
            }
            if (str_contains($url, 'umeng.uapp.getActiveUsers')) {
                return Http::response(['activeUserInfo' => [['date' => '2026-12-03', 'value' => 9]]]);
            }
            if (str_contains($url, 'umeng.uapp.getDailyData')) {
                return Http::response(['dailyData' => [
                    'date' => '2026-12-03', 'activityUsers' => 1, 'newUsers' => 1, 'launches' => 20, 'totalUsers' => 100,
                ]]);
            }
            if (str_contains($url, 'umeng.uapp.getChannelData')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $this->assertNotSame('', $query['_aop_signature'] ?? '');

                return Http::response([
                    'totalPage' => 1,
                    'channelInfos' => [[
                        'channel' => '华为应用市场',
                        'newUser' => 3,
                        'activeUser' => 5,
                        'launch' => 8,
                        'totalUser' => 40,
                    ]],
                ]);
            }

            return Http::response(['error_code' => 'unexpected', 'error_message' => $url], 500);
        });

        $result = app(UmengStatsSyncService::class)->sync(
            Carbon::parse('2026-12-03'),
            Carbon::parse('2026-12-03'),
            7
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['warnings']);
        $total = DB::table('umeng_daily_stats')->where('market_channel', '')->first();
        $channel = DB::table('umeng_daily_stats')->where('market_channel', 'huawei')->first();
        $this->assertSame(4, (int) $total->new_users);
        $this->assertSame(9, (int) $total->active_users);
        $this->assertSame(20, (int) $total->launches);
        $this->assertSame(100, (int) $total->total_users);
        $this->assertSame(3, (int) $channel->new_users);
        $this->assertSame(5, (int) $channel->active_users);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->integer('app_id');
            $table->string('market_channel')->default('');
            $table->integer('reg_time');
            $table->string('uuid')->default('');
            $table->boolean('is_del')->default(false);
            $table->boolean('is_reg')->default(false);
        });
        DB::connection()->getPdo()->sqliteCreateFunction('FROM_UNIXTIME', fn ($time) => date('Y-m-d H:i:s', (int) $time), 1);
        DB::table('users')->insert([
            'app_id' => 7,
            'market_channel' => 'huawei',
            'reg_time' => Carbon::parse('2026-12-03 08:00:00')->timestamp,
            'uuid' => 'user-1',
            'is_reg' => 1,
        ]);

        $service = app(UserStatisticsService::class);
        $filter = ['app_id' => 7, 'start_date' => '2026-12-03', 'end_date' => '2026-12-03', 'source' => 'umeng'];
        $this->assertSame([
            'active_users' => 9, 'new_users' => 4, 'registered_users' => 1, 'register_rate' => 25.0,
        ], $service->reportBasic($filter));
        $this->assertSame(5, $service->reportBasic($filter + ['market_channel' => 'huawei'])['active_users']);
        $this->assertSame(33.33, $service->reportBasic($filter + ['market_channel' => 'huawei'])['register_rate']);
        $this->assertSame(9, $service->reportByApp($filter)[0]['active_users']);
        $this->assertSame('示例应用', $service->reportByApp($filter)[0]['app_name']);
        $channels = array_column($service->reportByChannel($filter), null, 'market_channel');
        $this->assertSame(5, $channels['huawei']['active_users']);
        $this->assertSame('华为', $channels['huawei']['channel_name']);
        $this->assertSame(1, $channels['huawei']['registered_users']);
        $this->assertSame(33.33, $channels['huawei']['register_rate']);
        $this->assertSame([9], $service->reportTrend($filter)['series'][0]['data']);
        $this->assertSame([4], $service->reportTrend($filter)['series'][1]['data']);
    }

    public function test_channel_aliases_map_umeng_names_onto_backend_codes(): void
    {
        $service = app(UmengStatsSyncService::class);

        $this->assertSame('ios', $service->normalizeChannel('App Store'));
        $this->assertSame('ios', $service->normalizeChannel('AppStore'));
        $this->assertSame('ios', $service->normalizeChannel('app_store'));
        $this->assertSame('ios', $service->normalizeChannel('ios_appstore'));
        $this->assertSame('rongyao', $service->normalizeChannel('honor'));
        $this->assertSame('hongmeng', $service->normalizeChannel('ohos'));
        $this->assertSame('google', $service->normalizeChannel('Google'));
        $this->assertSame('uc', $service->normalizeChannel('Uc'));
        $this->assertSame('huawei', $service->normalizeChannel('华为应用市场'));
        $this->assertSame('android_default', $service->normalizeChannel('android_default'));
    }

    public function test_bind_apps_writes_unique_matches_and_skips_ambiguous_names(): void
    {
        Schema::create('system_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('platform')->default('');
            $table->integer('is_del')->default(0);
            $table->string('umeng_app_key')->default('');
            $table->unsignedInteger('update_time')->nullable();
        });
        DB::table('system_apps')->insert([
            ['id' => 1, 'name' => '文墨天机', 'platform' => 'android', 'is_del' => 0, 'umeng_app_key' => ''],
            ['id' => 2, 'name' => '班主任', 'platform' => 'android', 'is_del' => 0, 'umeng_app_key' => ''],
            ['id' => 3, 'name' => '洛雪音乐', 'platform' => 'ios', 'is_del' => 0, 'umeng_app_key' => ''],
            ['id' => 4, 'name' => '洛雪音乐', 'platform' => 'ios', 'is_del' => 0, 'umeng_app_key' => ''],
            ['id' => 5, 'name' => '宫神星', 'platform' => 'android', 'is_del' => 0, 'umeng_app_key' => 'manual-key'],
        ]);
        Http::fake(function ($request) {
            if (!str_contains($request->url(), 'getAppList')) {
                return Http::response(['error_code' => 'unexpected', 'error_message' => 'no'], 500);
            }

            return Http::response(['totalPage' => 1, 'appInfos' => [
                ['appkey' => 'key-tianji', 'name' => '文墨天机', 'platform' => 'android'],
                ['appkey' => 'key-teacher', 'name' => '班主任-Android', 'platform' => 'android'],
                ['appkey' => 'key-music', 'name' => '洛雪音乐', 'platform' => 'iphone'],
                ['appkey' => 'key-other', 'name' => '宫神星', 'platform' => 'android'],
                ['appkey' => 'key-pulse', 'name' => '把脉', 'platform' => 'iphone'],
            ]]);
        });

        $result = app(UmengStatsSyncService::class)->bindApps();

        $this->assertEqualsCanonicalizing([1, 2], array_column($result['bound'], 'id'));
        $this->assertSame('key-tianji', DB::table('system_apps')->where('id', 1)->value('umeng_app_key'));
        $this->assertSame('key-teacher', DB::table('system_apps')->where('id', 2)->value('umeng_app_key'));
        $this->assertSame('', DB::table('system_apps')->where('id', 3)->value('umeng_app_key'));
        $this->assertSame('manual-key', DB::table('system_apps')->where('id', 5)->value('umeng_app_key'));
        $this->assertSame(['把脉'], array_column($result['unmatched'], 'umeng_name'));
        $this->assertEqualsCanonicalizing(['洛雪音乐', '宫神星'], array_column($result['ambiguous'], 'umeng_name'));
    }
}
