<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SystemAppPlatform extends Model
{
    public const CREATED_AT = 'create_time';
    public const UPDATED_AT = 'update_time';

    // 旧后台及旧客户端仍从主表读取默认平台。
    public const MIRROR_FIELDS = [
        'platform', 'package_name', 'push_channel', 'uPush_app_key', 'uPush_app_secret',
        'jPush_app_key', 'jPush_app_secret', 'umeng_app_key', 'umeng_app_secret', 'ad_switch',
        'topon_app_id', 'topon_app_key', 'pangolin_app_id', 'pangolin_app_key',
        'gromore_app_id', 'gromore_app_key', 'youlianghui_app_id', 'youlianghui_app_key',
        'splash_ad_code', 'interstitial_ad_code', 'native_ad_code', 'banner_ad_code', 'draw_ad_code',
    ];

    protected $fillable = ['is_enable', ...self::MIRROR_FIELDS];
    protected $casts = ['is_enable' => 'integer', 'ad_switch' => 'integer'];

    public function app(): BelongsTo
    {
        return $this->belongsTo(SystemApp::class, 'app_id');
    }

    /** 优先按包名匹配平台，缺少包名时才看平台名，避免返回另一端的配置。 */
    public static function forClient(int $appId, ?string $package, ?string $platform): ?array
    {
        $rows = cache()->remember("system_app_platforms:$appId", 3600, fn () =>
            self::query()->where('app_id', $appId)->get()->toArray()
        );
        if (!$rows) {
            return null;
        }
        // 历史未配置平台的应用（10001）继续使用原应用配置。
        if (count($rows) === 1 && $rows[0]['platform'] === '') {
            return $rows[0];
        }
        if ($package !== null) {
            foreach ($rows as $row) {
                if ($row['package_name'] === $package) {
                    return $row;
                }
            }
        } elseif ($platform !== null) {
            foreach ($rows as $row) {
                if ($row['platform'] === $platform) {
                    return $row;
                }
            }
        }
        // 部分旧单平台客户端没有上报标准平台名。
        if (count($rows) === 1 && $package === null) {
            return $rows[0];
        }

        throw new \App\Exceptions\ApiException('应用平台或包名不匹配');
    }

    /** 同时清除应用基础信息和平台配置缓存，避免两者版本不一致。 */
    public static function forgetCache(int $appId): void
    {
        cache()->forget("system_apps:$appId");
        cache()->forget("system_app_platforms:$appId");
    }
}
