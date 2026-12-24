<?php

namespace App\Console\Commands;

use App\Models\SystemApp;
use App\Models\SystemAppPlatform;
use App\Support\Services\AppPackageMap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncAppPlatforms extends Command
{
    protected $signature = 'app:sync-platforms {--apply : 将旧后台的默认平台变更同步到平台表}';
    protected $description = '核对回滚期间新增或编辑的应用，默认只预览';

    public function handle(): int
    {
        $apply = $this->option('apply');
        $changes = [];
        $conflicts = [];
        DB::transaction(function () use ($apply, &$changes, &$conflicts) {
            $query = SystemApp::query()->where('is_del', 0)->orderBy('id');
            if ($apply) {
                $query->lockForUpdate();
            }
            foreach ($query->with('platforms')->get() as $app) {
                $rows = $app->platforms;
                $primary = $rows->first();
                if ($primary && $primary->platform !== $app->platform) {
                    $conflicts[] = $app->id;
                    continue;
                }
                if ($rows->skip(1)->contains('package_name', $app->package_name)) {
                    $conflicts[] = $app->id;
                    continue;
                }
                $primary ??= $app->platforms()->make(['is_enable' => 1]);
                $primary->fill($app->only(SystemAppPlatform::MIRROR_FIELDS));
                if (!$primary->exists || $primary->isDirty()) {
                    $changes[$app->id] = $primary;
                }
            }
            if ($apply && !$conflicts) {
                foreach ($changes as $platform) {
                    $platform->save();
                }
            }
        });

        if ($conflicts) {
            $this->error('默认平台类型或包名冲突，请先核对应用：' . implode(', ', $conflicts));
            return self::FAILURE;
        }
        if ($apply) {
            DB::afterCommit(function () use ($changes) {
                foreach (array_keys($changes) as $id) {
                    SystemAppPlatform::forgetCache($id);
                }
                AppPackageMap::rebuild();
            });
        }
        $this->info(($apply ? '已同步' : '待同步') . count($changes) . ' 个默认平台 ' . implode(', ', array_keys($changes)));
        return self::SUCCESS;
    }
}
