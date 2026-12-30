<?php

namespace Tests\Unit;

use App\Exceptions\AdminException;
use App\Models\SystemAppPlatform;
use App\Services\App\AppsService;
use App\Support\Services\ClientRequestContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AppPlatformTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'platform_test', 'cache.default' => 'array',
            'database.connections.platform_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        Schema::create('system_apps', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_del')->default(false);
            $table->boolean('is_enable')->default(true);
            $table->integer('create_time')->default(1);
            $table->integer('update_time')->default(1);
            foreach (SystemAppPlatform::MIRROR_FIELDS as $key) {
                if ($key === 'ad_switch') {
                    $table->boolean($key)->default(false);
                } else {
                    $table->string($key)->default('');
                }
            }
        });
        foreach ([10001 => '', 10027 => 'android', 10072 => 'hongmeng', 10100 => 'ios'] as $id => $platform) {
            DB::table('system_apps')->insert(['id' => $id, 'platform' => $platform,
                'package_name' => 'pkg.' . $id, 'is_del' => $id === 10100]);
        }
        DB::beginTransaction();
        $migration = require database_path('migrations/2026_12_22_000001_create_system_app_platforms_table.php');
        $migration->up();
        $migration->up();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_backfill_is_repeatable_and_keeps_legacy_identity(): void
    {
        $this->assertSame([10001 => '', 10027 => 'android', 10072 => 'hongmeng'],
            DB::table('system_app_platforms')->orderBy('app_id')->pluck('platform', 'app_id')->all());
        foreach ([10072 => 10027, 10074 => 10056] as $old => $new) {
            $request = Request::create('/');
            $request->headers->set('App-Id', (string) $old);

            $this->assertSame((string) $old, ClientRequestContext::appId($request));
            if (!Schema::hasTable('app_merge_batches')) {
                Schema::create('app_merge_batches', function (Blueprint $table) {
                    $table->id();
                    $table->integer('source_app_id');
                    $table->integer('target_app_id');
                    $table->string('state');
                });
            }
            DB::table('app_merge_batches')->insert(['source_app_id' => $old, 'target_app_id' => $new, 'state' => 'active']);
            $this->assertSame((string) $new, ClientRequestContext::appId($request));
            $this->assertSame((string) $old, ClientRequestContext::rawAppId($request));
            $request->headers->set('Package-Name', 'wrong');
            $this->assertNull(ClientRequestContext::appId($request));
        }
    }

    public function test_rollback_edits_sync_only_to_primary_and_preview_does_not_write(): void
    {
        $service = app(AppsService::class);
        $service->save(['id' => 10027, 'platforms' => [
            ['platform' => 'android', 'package_name' => 'primary'],
            ['platform' => 'hongmeng', 'package_name' => 'second', 'umeng_app_key' => 'other'],
        ]]);
        $apps = DB::table('system_apps')->where('id', 10027);
        $this->assertSame('primary', $apps->value('package_name'));
        $apps->update(['package_name' => 'changed']);
        DB::table('system_apps')->insert(['id' => 10200, 'platform' => 'ios', 'package_name' => 'new']);
        $this->assertSame(0, Artisan::call('app:sync-platforms'));
        $this->assertDatabaseHas('system_app_platforms', ['app_id' => 10027, 'package_name' => 'primary']);
        $this->assertDatabaseMissing('system_app_platforms', ['app_id' => 10200]);
        $this->assertSame(0, Artisan::call('app:sync-platforms', ['--apply' => true]));
        $this->assertDatabaseHas('system_app_platforms', ['app_id' => 10200, 'package_name' => 'new']);
        $this->assertSame('changed', SystemAppPlatform::forClient(10027, null, 'android')['package_name']);
        $this->assertSame('other', SystemAppPlatform::forClient(10027, 'second', null)['umeng_app_key']);
    }

    public function test_duplicate_platform_is_rejected_without_modifying_original(): void
    {
        try {
            app(AppsService::class)->save(['id' => 10027, 'platforms' => [
                ['platform' => 'android', 'package_name' => 'first'],
                ['platform' => 'android', 'package_name' => 'second'],
            ]]);
            $this->fail('Duplicate platform accepted');
        } catch (AdminException $e) {
            $this->assertSame('同一平台只允许一个包名', $e->getMessage());
        }
        $this->assertDatabaseHas('system_apps', ['id' => 10027, 'package_name' => 'pkg.10027']);
    }
}
