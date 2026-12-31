<?php

namespace Tests\Unit;

use App\Models\AppAdRevenueDaily;
use App\Services\Statistics\GroMoreOpenApiClient;
use App\Services\Statistics\GroMoreRevenueSyncService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class GroMoreRevenueSyncTest extends TestCase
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
        config()->set('gromore.host', 'https://www.csjplatform.com');
        config()->set('gromore.user_id', '10001');
        config()->set('gromore.role_id', '10001');
        config()->set('gromore.security_key', 'test-security-key');
        config()->set('gromore.page_size', 500);
        Carbon::setTestNow(Carbon::parse('2026-12-31 04:42:00'));

        Schema::create('system_apps', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->integer('is_del')->default(0);
            $table->string('gromore_app_id')->default('');
            $table->string('package_name')->default('');
        });
        Schema::create('app_ad_revenue_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedInteger('app_id');
            $table->string('platform', 32)->default('');
            $table->string('platform_name', 64)->default('');
            $table->string('slot_id', 128)->default('');
            $table->string('slot_name', 128)->default('');
            $table->string('ad_type', 32)->default('');
            $table->unsignedInteger('request_count')->default(0);
            $table->unsignedInteger('success_count')->default(0);
            $table->unsignedInteger('show_count')->default(0);
            $table->unsignedInteger('click_count')->default(0);
            $table->decimal('ad_revenue', 12, 2)->default(0);
            $table->string('data_status', 32)->default('completed');
            $table->string('collect_message', 255)->default('');
            $table->dateTime('collected_at')->nullable();
            $table->timestamps();
            $table->unique(['date', 'app_id', 'platform', 'slot_id']);
        });
        DB::table('system_apps')->insert([
            'id' => 10016,
            'name' => '违拍拍',
            'is_del' => 0,
            'gromore_app_id' => '5832000',
            'package_name' => 'com.example.demo',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_sign_sorts_params_and_appends_security_key(): void
    {
        $client = app(GroMoreOpenApiClient::class);
        $params = [
            'version' => '2.0',
            'user_id' => '10001',
            'sign' => 'ignore-me',
            'role_id' => '10001',
            'empty' => '',
            'sign_type' => 'MD5',
            'current_time' => '2022-01-06 16:10:54',
        ];

        $this->assertSame(
            md5('current_time=2022-01-06 16:10:54&role_id=10001&sign_type=MD5&user_id=10001&version=2.0test-security-key'),
            $client->sign($params, 'test-security-key')
        );
    }

    public function test_daily_sync_writes_gromore_rows(): void
    {
        Http::fake(function ($request) {
            $this->assertStringContainsString('/union_media/open/api/mediation/get_daily_income_report_data', $request->url());
            $query = $request->data();
            $this->assertSame('date,site_id,ad_unit_id,ad_unit_type', $query['dimensions'] ?? '');
            $this->assertSame('5832000', $query['site_ids'] ?? '');
            $this->assertSame('2026-12-30', $query['start_date'] ?? '');
            $this->assertNotSame('', $query['sign'] ?? '');
            $this->assertArrayNotHasKey('security_key', $query);
            $this->assertArrayNotHasKey('current_time', $query);

            return Http::response([
                'code' => '100',
                'message' => '',
                'data' => [
                    'has_next' => 0,
                    'currency' => 'cny',
                    'total' => 1,
                    'report_list' => [[
                        'site_id' => '5832000',
                        'ad_unit_id' => 'slot-1',
                        'ad_unit_type' => '5',
                        'req_cnt' => '10',
                        'ret_cnt' => '8',
                        'imp_cnt' => '6',
                        'clk_cnt' => '1',
                        'revenue' => '1.20',
                        'api_revenue' => '1.50',
                    ]],
                ],
            ]);
        });

        $result = app(GroMoreRevenueSyncService::class)->sync(
            Carbon::parse('2026-12-30'),
            Carbon::parse('2026-12-30'),
            10016
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['rows']);
        $row = AppAdRevenueDaily::query()->first();
        $this->assertSame('gromore', $row->platform);
        $this->assertSame('slot-1', $row->slot_id);
        $this->assertSame('激励视频', $row->ad_type);
        $this->assertSame(6, $row->show_count);
        $this->assertEquals(1.50, $row->ad_revenue);
        $this->assertSame('天级日报，API收益', $row->collect_message);
        $this->assertEquals(1.50, AppAdRevenueDaily::query()->sum('ad_revenue'));
    }

    public function test_daily_sync_falls_back_to_estimated_revenue_when_api_revenue_is_zero(): void
    {
        Http::fake([
            'https://www.csjplatform.com/*' => Http::response([
                'code' => '100',
                'data' => [
                    'has_next' => 0,
                    'report_list' => [[
                        'site_id' => '5832000',
                        'ad_unit_id' => 'slot-1',
                        'ad_unit_type' => '3',
                        'req_cnt' => '10',
                        'ret_cnt' => '8',
                        'imp_cnt' => '6',
                        'clk_cnt' => '1',
                        'revenue' => '0.47',
                        'api_revenue' => '0',
                    ]],
                ],
            ]),
        ]);

        $result = app(GroMoreRevenueSyncService::class)->sync(
            Carbon::parse('2026-12-30'),
            Carbon::parse('2026-12-30'),
            10016
        );

        $this->assertSame([], $result['errors']);
        $row = AppAdRevenueDaily::query()->first();
        $this->assertEquals(0.47, $row->ad_revenue);
        $this->assertSame(AppAdRevenueDaily::STATUS_PARTIAL, $row->data_status);
        $this->assertSame('天级日报，预估收益，API收益待回传', $row->collect_message);
    }

    public function test_today_sync_uses_hourly_report(): void
    {
        Http::fake(function ($request) {
            $this->assertStringContainsString('/union_media/open/api/v1/mediation/get_hour_report_data', $request->url());
            $query = $request->data();
            $this->assertSame('site_id,adunit_id,adunittype', $query['dimensions'] ?? '');
            $this->assertSame('2026-12-31 00:00:00', $query['start_time'] ?? '');
            $this->assertSame('2026-12-31 05:00:00', $query['end_time'] ?? '');
            $this->assertArrayHasKey('current_time', $query);
            $this->assertArrayNotHasKey('timestamp', $query);

            return Http::response([
                'code' => '100',
                'data' => [
                    'total' => 2,
                    'reportlist' => [
                        [
                            'site_id' => '5832000',
                            'adunit_id' => 'slot-1',
                            'adunittype' => '3',
                            'req_cnt' => '4',
                            'ret_cnt' => '3',
                            'imp_cnt' => '2',
                            'clk_cnt' => '1',
                            'revenue' => '0.40',
                        ],
                        [
                            'site_id' => '5832000',
                            'adunit_id' => 'slot-1',
                            'adunittype' => '3',
                            'req_cnt' => '6',
                            'ret_cnt' => '5',
                            'imp_cnt' => '3',
                            'clk_cnt' => '0',
                            'revenue' => '0.60',
                        ],
                    ],
                ],
            ]);
        });

        $result = app(GroMoreRevenueSyncService::class)->sync(
            Carbon::parse('2026-12-31'),
            Carbon::parse('2026-12-31'),
            10016
        );

        $this->assertSame([], $result['errors']);
        $row = AppAdRevenueDaily::query()->first();
        $this->assertSame(10, $row->request_count);
        $this->assertSame(5, $row->show_count);
        $this->assertEquals(1.00, $row->ad_revenue);
        $this->assertSame('小时级汇总，预估收益', $row->collect_message);
    }

    public function test_failed_pull_keeps_previous_revenue(): void
    {
        AppAdRevenueDaily::query()->create([
            'date' => '2026-12-30',
            'app_id' => 10016,
            'platform' => 'gromore',
            'platform_name' => 'GroMore',
            'slot_id' => 'slot-1',
            'ad_revenue' => 9.9,
            'data_status' => AppAdRevenueDaily::STATUS_COMPLETED,
        ]);

        Http::fake([
            'https://www.csjplatform.com/*' => Http::response([
                'code' => '101',
                'message' => '身份验证失败',
            ]),
        ]);

        $result = app(GroMoreRevenueSyncService::class)->sync(
            Carbon::parse('2026-12-30'),
            Carbon::parse('2026-12-30'),
            10016
        );

        $this->assertNotSame([], $result['errors']);
        $row = AppAdRevenueDaily::query()->first();
        $this->assertEquals(9.9, $row->ad_revenue);
        $this->assertSame(AppAdRevenueDaily::STATUS_FAILED, $row->data_status);
    }
}
