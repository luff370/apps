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

    public static function forOrder(MemberOrder $order, string $channel, string $type, ?string $platform, ?string $version = null): ?self
    {
        $query = self::query()->where('app_id', $order->app_id)
            ->where('pay_channel', $channel)->where('pay_type', $type)->where('status', true);

        // 小程序预下单不携带原客户端请求头，沿用拉起时已选定的商户。
        if (!$platform && $type === self::PayTypeMini && $order->mch_id
            && $order->pay_type === $channel && $order->pay_source === $type) {
            $query->where('mch_id', $order->mch_id);
        } else {
            $query->forPlatform($platform);
        }
        $rows = $query->get();
        // 旧应用只有通用配置，沿用原来的首条规则。小程序仍按排序取配置。
        if (!$rows->contains(fn (self $row) => $row->platformSpecific()) && $type !== self::PayTypeMini) {
            return $rows->first();
        }
        return $rows->sortBy([['sort', 'desc'], ['id', 'desc']])
            ->sortByDesc(fn (self $row) => $row->platformSpecific())
            ->first(fn (self $row) => !$platform || self::visibleForVersion($row->support_version, $version ?? $order->version));
    }

    // 旧应用可能仅维护联系人。已配置客服通道时，停用或平台不符不能回退。
    public static function usesLegacyContact(int $appId): bool
    {
        return !self::query()->where('app_id', $appId)
            ->where(fn (Builder $query) => $query->where('pay_type', self::PayTypeContact)
                ->orWhere('platform', '<>', 'all'))->exists();
    }

    public function platformSpecific(): bool
    {
        return ($this->platform ?? 'all') !== 'all';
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
