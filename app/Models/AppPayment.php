<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * Class AppPayment
 *
 * @property int $id
 * @property string $title
 * @property string $pay_app_id
 * @property string|null $app_secret
 * @property string|null $mini_original_id
 * @property string $app_id
 * @property string $mch_id
 * @property string $pay_type
 * @property string $pay_channel
 * @property string $return_url
 * @property string $notify_url
 * @property bool $status
 * @property string|null $support_version
 *
 * @package App\Models
 */
class AppPayment extends Model
{
    protected $table = 'app_payments';

    const CREATED_AT = 'create_time';

    const UPDATED_AT = 'update_time';

    protected $casts = [
        'virtual_config' => 'encrypted:array',
    ];

    protected $hidden = [
        'app_secret',
        'virtual_config',
    ];

    /** 保留当前平台与通用通道，优先使用平台专属配置。 */
    public function scopeForPlatform(Builder $query, ?string $platform): Builder
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('app_payments', 'platform')) {
            return $query;
        }
        return $query->whereIn('platform', ['all', $platform ?: 'all'])
            ->orderByRaw("CASE WHEN platform = 'all' THEN 1 ELSE 0 END");
    }

    protected $fillable = [
        'platform',
        'pay_app_id',
        'app_secret',
        'mini_original_id',
        'app_id',
        'mch_id',
        'pay_type',
        'pay_channel',
        'return_url',
        'notify_url',
        'remark',
        'status',
        'sort',
        'support_version',
        'virtual_config',
    ];

    const PayChannelWechat = 'wechat';
    const PayChannelAlipay = 'alipay';
    const PayChannelApple = 'apple';
    const PayChannelGoogle = 'google';

    public static function payChannelMap()
    {
        return [
            self::PayChannelWechat=>'微信支付',
            self::PayChannelAlipay=>'支付宝',
            self::PayChannelApple=>'苹果支付',
            self::PayChannelGoogle=>'谷歌支付',
        ];
    }

    const PayTypeH5 = 'h5';
    const PayTypeMini = 'mini';
    const PayTypeMiniVirtual = 'mini_virtual';

    /** App 拉起小程序后进入的支付页，query 由客户端拼 order_no。 */
    const MiniPayPath = 'pages/pay/index';
    const PayTypeApp = 'app';
    const PayTypeContact = 'contact';

    public static function payTypeMap()
    {
        return [
            self::PayTypeH5 => 'H5支付',
            self::PayTypeMini => '小程序支付',
            self::PayTypeMiniVirtual => '小程序虚拟支付',
            self::PayTypeApp => 'App支付',
            self::PayTypeContact => '联系人',
        ];
    }

    /**
     * 未填支持版本时所有客户端都可见。填了之后，客户端版本大于等于该版本才可见。
     */
    public static function visibleForVersion(?string $supportVersion, ?string $clientVersion): bool
    {
        $supportVersion = self::normalizeVersion($supportVersion);
        if ($supportVersion === '') {
            return true;
        }

        $clientVersion = self::normalizeVersion($clientVersion);
        if ($clientVersion === '') {
            return false;
        }

        return version_compare($clientVersion, $supportVersion, '>=');
    }

    private static function normalizeVersion(?string $version): string
    {
        $version = trim((string) $version);
        if (str_starts_with(strtolower($version), 'v')) {
            $version = substr($version, 1);
        }

        return trim($version);
    }

    /** 列表和下单共用。每种支付渠道和类型只保留当前版本可用的最高优先级配置。 */
    public static function available(int $appId, ?string $platform, ?string $version): \Illuminate\Support\Collection
    {
        return self::query()->where('app_id', $appId)->where('status', true)
            ->forPlatform($platform)->orderByDesc('sort')->orderByDesc('id')->get()
            ->filter(fn (self $row) => self::visibleForVersion($row->support_version, $version))
            ->unique(fn (self $row) => [$row->pay_channel, $row->pay_type]);
    }

    /** 小程序预下单缺少原客户端请求头时，沿用拉起小程序时选定的微信商户。 */
    public static function miniPrepayChannel(MemberOrder $order): ?self
    {
        $query = self::query()->where('app_id', $order->app_id)->where('status', true)
            ->where('pay_channel', self::PayChannelWechat)->where('pay_type', self::PayTypeMini);
        if ($order->mch_id && $order->pay_type === self::PayChannelWechat && $order->pay_source === self::PayTypeMini) {
            $query->where('mch_id', $order->mch_id);
        } else {
            $query->forPlatform(null);
        }

        return $query->orderByDesc('sort')->orderByDesc('id')->first();
    }

    public function scopeWechatVirtual(Builder $query): Builder
    {
        return $query->where('pay_channel', self::PayChannelWechat)
            ->where('pay_type', self::PayTypeMiniVirtual);
    }

    public function app()
    {
        return $this->belongsTo(SystemApp::class);
    }

    public function payment()
    {
        return $this->belongsTo(SystemPayment::class,'mch_id','mch_id');
    }
}
