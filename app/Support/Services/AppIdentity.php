<?php

namespace App\Support\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 只有已提交且未回滚的批次可以改变业务身份。 */
class AppIdentity
{
    public static function batch(int $id): ?int
    {
        foreach (config('app_legacy.mappings', []) as $source => $map) {
            if ($source !== $id && $map['app_id'] !== $id) {
                continue;
            }
            // 仅在当前 HTTP 请求内复用批次，命令行事务和回滚始终读取最新状态。
            $attributes = app()->runningInConsole() ? null : request()->attributes;
            $key = 'app_merge_batch_' . $source;
            if ($attributes?->has($key)) {
                return $attributes->get($key);
            }
            $batch = Schema::hasTable('app_merge_batches')
                ? DB::table('app_merge_batches')->where('source_app_id', $source)
                    ->where('target_app_id', $map['app_id'])->where('state', 'active')->value('id')
                : null;
            $attributes?->set($key, $batch);
            return $batch;
        }
        return null;
    }

    // 仅传包名时，平台表返回的是主应用 ID。按旧包名还原鸿蒙客户端原先使用的协议 ID。
    public static function protocolId(int $appId, string $package): int
    {
        foreach (config('app_legacy.mappings', []) as $source => $map) {
            if ($appId === $map['app_id'] && $package === $map['package_name'] && self::batch($appId)) {
                return $source;
            }
        }
        return $appId;
    }

    public static function platform(int $rawId): ?string
    {
        foreach (config('app_legacy.mappings', []) as $source => $map) {
            if ($rawId === $source || $rawId === $map['app_id']) {
                return self::batch($rawId) ? ($rawId === $source ? $map['platform'] : 'android') : null;
            }
        }
        return null;
    }

    public static function sessionBatch(int $appId, int $userId): ?int
    {
        $batch = self::batch($appId);
        if ($batch && DB::table('app_merge_users')->where('batch_id', $batch)
            ->where('target_user_id', $userId)->whereColumn('source_user_id', '<>', 'target_user_id')->exists()) {
            return $batch;
        }
        return null;
    }
}
