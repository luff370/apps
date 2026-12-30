<?php

namespace Tests\Unit;

use App\Models\SystemAppPlatform;
use App\Services\App\AppMergeJournal;
use App\Services\App\AppMergePlan;
use App\Services\App\AppMergeService;
use App\Support\Services\ClientRequestContext;
use App\Support\Utils\Token;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AppMergeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'merge_test', 'cache.default' => 'array',
            'database.connections.merge_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        Schema::create('system_apps', function (Blueprint $t) {
            $t->id();
            $t->integer('mer_id')->default(1);
            $t->integer('is_del')->default(0);
            $t->integer('create_time')->default(1);
            $t->integer('update_time')->default(1);
            foreach (SystemAppPlatform::MIRROR_FIELDS as $key) {
                if ($key === 'ad_switch') {
                    $t->boolean($key)->default(false);
                } else {
                    $t->string($key)->default('');
                }
            }
        });
        DB::table('system_apps')->insert([
            ['id' => 10027, 'platform' => 'android', 'package_name' => 'test.android'],
            ['id' => 10072, 'platform' => 'hongmeng', 'package_name' => 'com.hanrun.wmzwhos'],
        ]);
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            foreach (['account', 'password', 'uuid', 'app_id', 'token'] as $key) {
                $t->string($key)->default('');
            }
            foreach (['is_reg', 'status', 'is_del', 'balance', 'integral', 'is_vip', 'vip_type', 'overdue_time'] as $key) {
                $t->integer($key)->default(in_array($key, ['is_reg', 'status']) ? 1 : 0);
            }
            $t->dateTime('expires_date')->nullable();
        });
        foreach (AppMergeService::RELATED + ['app_payments' => null, 'app_pay_contact_apps' => null,
            'app_version_plan_tasks' => null] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key, $table) {
                $t->id();
                $t->integer('app_id')->default(0);
                if ($key) {
                    $t->integer($key);
                }
                $t->string('uuid')->default('');
                $t->integer('plan_id')->nullable();
                $t->string('pay_status')->nullable();
                if (!in_array($table, ['app_payments', 'member_orders'], true)) {
                    $t->string('platform')->default('all');
                }
            });
        }
        foreach (['2026_12_22_000001_create_system_app_platforms_table', '2026_12_23_000001_create_app_merge_tables',
            '2026_12_24_000001_add_platform_to_member_orders'] as $migration) {
            (require database_path("migrations/$migration.php"))->up();
        }
        foreach ([1 => 10027, 2 => 10072, 3 => 10072] as $uid => $app) {
            DB::table('users')->insert(['id' => $uid, 'app_id' => $app, 'account' => $uid === 3 ? 'other' : 'same',
                'password' => "test-$uid", 'uuid' => "device-$uid"]);
            DB::table('user_profile')->insert(['app_id' => $app, 'user_id' => $uid, 'uuid' => "device-$uid"]);
        }
        foreach ([10027, 10072] as $app) {
            DB::table('app_payments')->insert(['app_id' => $app]);
            DB::table('user_whitelist')->insert(['app_id' => $app]);
        }
        DB::table('member_orders')->insert([
            ['app_id' => 10072, 'user_id' => 2, 'pay_status' => 'paid'],
            ['app_id' => 10027, 'user_id' => 1, 'pay_status' => 'paid'],
        ]);
        request()->headers->set('App-Id', '10072');
    }

    private function review(): array
    {
        $plan = app(AppMergePlan::class)->inspect(10072, 10027);
        $this->assertSame([], $plan['issues']);
        $this->assertCount(1, $plan['conflicts']);
        return [['verified' => true] + $plan['conflicts'][0]];
    }

    public function test_verify_all_merges_current_pairs_without_a_file(): void
    {
        DB::table('users')->insert(['id' => 4, 'app_id' => 10027, 'account' => 'other',
            'password' => 'test-4', 'uuid' => 'device-4']);
        $this->artisan('app:merge 10072 10027 --execute --verify-all')->assertSuccessful();
        $this->assertDatabaseHas('users', ['id' => 2, 'app_id' => 10027, 'password' => 'test-2', 'is_del' => 0]);
        $this->assertDatabaseHas('users', ['id' => 3, 'app_id' => 10027, 'password' => 'test-3', 'is_del' => 0]);
        $this->assertDatabaseHas('users', ['id' => 1, 'is_del' => 1]);
        $this->assertDatabaseHas('users', ['id' => 4, 'is_del' => 1]);
        $this->assertDatabaseHas('app_merge_batches', ['state' => 'active']);
    }

    public function test_verify_all_requires_explicit_execution_and_preserves_preflight_checks(): void
    {
        foreach (['--execute', '--verify-all', '--execute --verify-all --review=x',
            '--execute --verify-all --dry-run', '--execute --verify-all --export=x'] as $flags) {
            $this->artisan("app:merge 10072 10027 $flags")->assertFailed();
        }
        DB::table('users')->where('id', 2)->update(['balance' => 1]);
        $this->artisan('app:merge 10072 10027 --execute --verify-all')->assertFailed();
        $this->assertDatabaseCount('app_merge_batches', 0);
        $this->assertDatabaseHas('users', ['id' => 1, 'password' => 'test-1']);
    }

    public function test_reviewed_pair_keeps_harmony_password_and_can_round_trip(): void
    {
        $before = AppMergeJournal::digest(10072, 10027);
        $service = app(AppMergeService::class);
        $old = Token::generate(['user_id' => 2]);
        request()->headers->set('App-Id', '10027');
        $androidOld = Token::generate(['user_id' => 1]);
        request()->headers->set('App-Id', '10072');
        $batch = $service->execute(10072, 10027, $this->review());
        $this->assertSame('10027', ClientRequestContext::appId());
        $this->assertSame('10072', ClientRequestContext::rawAppId());
        $this->assertSame('hongmeng', ClientRequestContext::platform());
        $this->assertDatabaseHas('users', ['id' => 2, 'app_id' => 10027, 'password' => 'test-2', 'is_del' => 0]);
        $this->assertDatabaseHas('users', ['id' => 1, 'app_id' => 10072, 'is_del' => 1, 'status' => 0]);
        $this->assertDatabaseHas('users', ['id' => 3, 'app_id' => 10027]);
        $this->assertDatabaseHas('member_orders', ['user_id' => 2, 'source_app_id' => 10072, 'app_id' => 10027, 'platform' => 'hongmeng']);
        $this->assertDatabaseHas('member_orders', ['user_id' => 2, 'source_app_id' => 10027, 'app_id' => 10027, 'platform' => 'android']);
        $this->assertSame(2, DB::table('user_profile')->where('user_id', 2)->count());
        $this->assertDatabaseHas('user_whitelist', ['app_id' => 10027, 'platform' => 'hongmeng']);
        $this->assertDatabaseHas('app_payments', ['app_id' => 10027, 'platform' => 'android']);
        $this->assertSame(2, Token::verify($old)['user_id']);
        request()->headers->set('App-Id', '10027');
        try {
            Token::verify($androidOld);
            $this->fail('已停用的安卓同名账号仍可使用旧登录态');
        } catch (\App\Exceptions\AuthException $e) {
            $this->assertStringContainsString('登录失效', $e->getMessage());
        }
        request()->headers->set('App-Id', '10072');
        $this->assertSame($service->rollback($batch, false), $service->rollback($batch, true));
        $this->assertSame($before, AppMergeJournal::digest(10072, 10027));
        $this->assertSame('10072', ClientRequestContext::appId());
    }

    public function test_over_limit_keeps_only_harmony_and_archived_rows_are_recoverable(): void
    {
        config(['user_archive.guest_limit' => 1]);
        $service = app(AppMergeService::class);
        $before = AppMergeJournal::digest(10072, 10027);
        $review = $this->review();
        $this->assertSame(1, $review[0]['archive_android_count']);
        $batch = $service->execute(10072, 10027, $review);
        $this->assertSame(['device-2'], DB::table('user_profile')->where('user_id', 2)->pluck('uuid')->all());
        $service->rollback($batch, true);
        $this->assertSame($before, AppMergeJournal::digest(10072, 10027));
    }

    public function test_member_above_free_limit_keeps_both_archives(): void
    {
        config(['user_archive.guest_limit' => 1, 'user_archive.member_limit' => 2]);
        DB::table('users')->where('id', 2)->update(['is_vip' => 1, 'vip_type' => 1, 'overdue_time' => time() + 3600]);
        $this->assertSame(0, $this->review()[0]['archive_android_count']);
    }

    public function test_changed_credentials_invalidate_review(): void
    {
        $review = $this->review();
        DB::table('users')->where('id', 2)->update(['password' => 'changed']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('尚未核实或数据发生变化');
        app(AppMergeService::class)->execute(10072, 10027, $review);
    }

    public function test_missing_journal_entry_cannot_leave_a_partial_restore(): void
    {
        $service = app(AppMergeService::class);
        $id = $service->execute(10072, 10027, $this->review());
        DB::table('app_merge_changes')->where('batch_id', $id)->where('table_name', 'users')->delete();
        try {
            $service->rollback($id, true);
            $this->fail('未发现不完整的恢复记录');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('恢复后数据与合并前不一致', $e->getMessage());
        }
        $this->assertSame('10027', ClientRequestContext::appId());
        $this->assertDatabaseHas('member_orders', ['user_id' => 2, 'app_id' => 10027]);
    }

    public function test_new_archive_blocks_rollback(): void
    {
        $service = app(AppMergeService::class);
        $id = $service->execute(10072, 10027, $this->review());
        DB::table('user_profile')->insert(['app_id' => 10027, 'user_id' => 1]);
        $this->expectExceptionMessage('停止自动回滚');
        $service->rollback($id, true);
    }

    public function test_paid_and_free_use_later_expiry_without_stacking(): void
    {
        $paid = (object) ['is_vip' => 1, 'vip_type' => 1, 'overdue_time' => time() + 10000];
        $free = (object) ['is_vip' => 1, 'vip_type' => 0, 'overdue_time' => time() + 20000];
        $result = AppMergePlan::membership($paid, $free);
        $this->assertSame(1, $result['vip_type']);
        $this->assertSame($free->overdue_time, $result['overdue_time']);
    }
}
