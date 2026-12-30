<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * Class SystemApp
 *
 * @property int $id
 * @property int $mer_id
 * @property string $name
 * @property string $beian_hao
 * @property string $url
 * @property string $logo
 * @property array|null $wechat
 * @property array|null $integral
 * @property array|null $pages_path
 * @property array|null $conf
 * @property bool $is_enable
 * @property int $is_del
 * @property int $create_time
 * @property int $update_time
 *
 * @package App\Models
 */
class SystemApp extends Model
{
    protected $table = 'system_apps';

    const CREATED_AT = 'create_time';

    const UPDATED_AT = 'update_time';

    public const PLATFORM_WEB = 'web';
    public const PLATFORM_MINI_PROGRAM = 'mini_program';
    public const ADMIN_APP_ID = 10077;

    private const MINI_PROGRAM_CHANNELS = ['wechat' => '微信', 'alipay' => '支付宝'];

    protected $casts = [
        'mer_id' => 'int',
        'markets' => 'json',
        'is_del' => 'int',
    ];

    protected $fillable = [
        'mer_id',
        'name',
        'package_name',
        'beian_hao',
        'logo',
        'platform',
        'markets',
        'is_enable',
        'score_switch',
        'auto_transfer_switch',
        'secret_key',
        'contact_type',
        'contact_email',
        'contact_number',
        'subscribe_switch',
        'push_channel',
        'uPush_app_key',
        'uPush_app_secret',
        'jPush_app_key',
        'jPush_app_secret',
        'umeng_app_key',
        'umeng_app_secret',
        'ad_switch',
        'topon_app_id',
        'topon_app_key',
        'pangolin_app_id',
        'pangolin_app_key',
        'gromore_app_id',
        'gromore_app_key',
        'youlianghui_app_id',
        'youlianghui_app_key',
        'allowlist_switch',
        'allowlist_ad_channel',
        'splash_ad_code',
        'interstitial_ad_code',
        'native_ad_code',
        'banner_ad_code',
        'draw_ad_code',
        'is_del',
        'create_time',
        'update_time',
    ];

    public function platforms(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(SystemAppPlatform::class, 'app_id')->orderBy('id');
    }

    public static function planPlatform(int $appId): ?string
    {
        $app = self::query()->find($appId);
        if (!$app || !in_array($app->platform, [self::PLATFORM_WEB, self::PLATFORM_MINI_PROGRAM], true)) {
            return $app?->platform;
        }
        // Web 无任务和小程序专用渠道的限制只适用于单平台应用。
        if (\Illuminate\Support\Facades\Schema::hasTable('system_app_platforms') && $app->platforms()->count() > 1) {
            return null;
        }

        return $app->platform;
    }

    public function planChannels(): array
    {
        $codes = $this->platforms->pluck('platform')->all() ?: [$this->platform];
        $channels = [];
        foreach ($codes as $code) {
            $channels += self::versionPlanChannels($code);
        }
        return $channels;
    }

    public static function normalizeIds(mixed $ids): array
    {
        $appIds = [];
        foreach ((array) $ids as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id !== false) {
                $appIds[$id] = $id;
            }
        }

        return array_values($appIds);
    }

    public static function platformsMap(): array
    {
        return [
            'ios' => '苹果',
            'android' => '安卓',
            'hongmeng' => '鸿蒙',
            self::PLATFORM_WEB => 'Web',
            self::PLATFORM_MINI_PROGRAM => '小程序',
        ];
    }

    public static function marketChannelsMap(): array
    {
        return [
            'ios' => '苹果',
            'google' => '谷歌',
            'huawei' => '华为',
            'hongmeng' => '鸿蒙',
            'rongyao' => '荣耀',
            'xiaomi' => '小米',
            'oppo' => 'OPPO',
            'vivo' => 'VIVO',
            'yingyongbao' => '应用宝',
            'baidu' => '百度',
            'pp' => 'pp助手',
            'uc' => 'UC助手',
            '360' => '360',
        ] + self::MINI_PROGRAM_CHANNELS;
    }

    public static function versionPlanChannels(?string $platform): array
    {
        return match ($platform) {
            self::PLATFORM_WEB => [],
            self::PLATFORM_MINI_PROGRAM => self::MINI_PROGRAM_CHANNELS,
            default => array_diff_key(self::marketChannelsMap(), self::MINI_PROGRAM_CHANNELS),
        };
    }

    /**
     * 渠道筛选别名：客户端有写错/历史值时一并查出
     */
    public static function marketChannelAliases(string $channel): array
    {
        $channel = trim($channel);
        if ($channel === '') {
            return [];
        }

        $groups = [
            ['yingyongbao', 'yingyongba', 'yyb'],
        ];
        foreach ($groups as $group) {
            if (in_array($channel, $group, true)) {
                return $group;
            }
        }

        return [$channel];
    }

    public static function marketChannelDisplayName(?string $channel): string
    {
        $channel = trim((string) $channel);
        if ($channel === '') {
            return '';
        }

        $map = self::marketChannelsMap();
        if (isset($map[$channel])) {
            return $map[$channel];
        }

        foreach (self::marketChannelAliases($channel) as $alias) {
            if (isset($map[$alias])) {
                return $map[$alias];
            }
        }

        return $channel;
    }

    public static function idToNameMap($filter = []): array
    {
        return self::query()->where('is_del', 0)
            ->when($filter, function (Builder $query) use ($filter) {
                $query->where($filter);
            })
            ->pluck('name', 'id')
            ->toArray();
    }

    public function merchant(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Merchant::class, 'id', 'mer_id');
    }
}
