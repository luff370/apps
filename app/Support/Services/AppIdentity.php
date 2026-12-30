<?php

namespace App\Support\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 只有已提交且未回滚的批次可以改变业务身份。 */
class AppIdentity
{
    /** 按主应用或原鸿蒙 ID 查生效中的合并批次。未合并或已回滚时返回 null。 */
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

    /** 按主应用 ID 和包名还原混淆及协议链接使用的旧 ID，例如 10027 的鸿蒙包返回 10072。 */
    public static function protocolId(int $appId, string $package): int
    {
        foreach (config('app_legacy.mappings', []) as $source => $map) {
            if ($appId === $map['app_id'] && $package === $map['package_name'] && self::batch($appId)) {
                return $source;
            }
        }
        return $appId;
    }

    /** 从合并前的 ID 判断客户端平台。无生效映射时返回 null，由请求上下文读取客户端上报值。 */
    public static function platform(int $rawId): ?string
    {
        foreach (config('app_legacy.mappings', []) as $source => $map) {
            if ($rawId === $source || $rawId === $map['app_id']) {
                return self::batch($rawId) ? ($rawId === $source ? $map['platform'] : 'android') : null;
            }
        }
        return null;
    }

    /** 仅为同名合并后保留的账号返回批次号，供登录校验识别合并前签发的旧令牌。 */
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
