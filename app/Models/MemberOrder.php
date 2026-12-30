<?php

/**
 * Created by Reliese Model.
 */

namespace App\Models;

use App\Exceptions\ApiException;
use Carbon\Carbon;

/**
 * Class MemberOrder
 *
 * @property int $id
 * @property int $app_id
 * @property string $mch_id
 * @property int $product_id
 * @property string $product_name
 * @property float $product_price
 * @property int $user_id
 * @property int $type
 * @property string $order_no
 * @property string $member_type
 * @property int $quantity
 * @property string $pay_type
 * @property string $pay_source
 * @property bool $paid
 * @property float $pay_price
 * @property int $refund_status
 * @property float $refund_price
 * @property int $refund_time
 * @property float $member_price
 * @property int $pay_time
 * @property string $trade_no
 * @property int $is_subscribe
 * @property int $is_free
 * @property int $is_permanent
 * @property int $vip_day
 * @property int $add_time
 * @property string $currency
 * @property string $subscribe_product_id
 * @property string $subscribe_status
 * @property int $subscribe_success_count
 * @property int $subscribe_fail_count
 * @property Carbon|null $purchase_date
 * @property Carbon|null $expires_date
 * @property bool $is_trial_period
 * @property string|null $latest_receipt
 * @property bool $is_del
 * @property string $remark
 * @property string $market_channel
 * @property string $version
 * @property string $ip
 * @property string $region
 *
 * @package App\Models
 */
class MemberOrder extends BaseModel
{
    protected $table = 'member_orders';

    const TYPE_SINGLE_PURCHASE = 1;

    const TYPE_SUBSCRIBE = 2;

    const TYPE_FREE = 3;

    const PAY_STATUS_UNPAID = 'unpaid';
    const PAY_STATUS_PAID = 'paid';
    const PAY_STATUS_FIELD = 'payment_failed';
    const PAY_STATUS_CLOSED = 'closed';
    const PAY_SOURCE_WECHAT_VIRTUAL = AppPayment::PayTypeMiniVirtual;

    const MEMBER_STATUS_ACTIVE = 'active';
    const MEMBER_STATUS_EXPIRED = 'expired';

    const REFUND_STATUS_NONE = 0;
    const REFUND_STATUS_PARTIAL = 1;
    const REFUND_STATUS_REFUNDED = 2;

    protected $casts = [
        'app_id' => 'int',
        'product_id' => 'int',
        'product_price' => 'float',
        'user_id' => 'int',
        'type' => 'int',
        'paid' => 'bool',
        'pay_price' => 'float',
        'refund_status' => 'int',
        'refund_price' => 'float',
        'refund_time' => 'int',
        'member_price' => 'float',
        'pay_time' => 'int',
        'is_subscribe' => 'int',
        'is_free' => 'int',
        'is_permanent' => 'int',
        'vip_day' => 'int',
        'purchase_date' => 'datetime',
        'expires_date' => 'datetime',
        'is_trial_period' => 'bool',
    ];

    /** 记录本次尝试的渠道和商户，实际到账以验签通过并成功入账的通知为准。 */
    public function startPayment(string $provider, string $type, string $merchant): void
    {
        // 待支付时允许换商户，最后一次写入只代表支付尝试。回调入账后，状态条件阻止后续覆盖。
        $fields = ['pay_type' => $provider, 'pay_source' => $type, 'mch_id' => $merchant];
        if (!array_diff_assoc($fields, $this->getAttributes())) {
            return;
        }
        $updated = self::query()->whereKey($this->id)->where('pay_status', self::PAY_STATUS_UNPAID)->update($fields);
        if (!$updated) {
            throw new ApiException('订单状态已变化，请刷新后重试');
        }
    }

    protected $fillable = [
        'source_app_id',
        'platform',
        'app_id',
        'mch_id',
        'product_id',
        'product_name',
        'product_price',
        'user_id',
        'type',
        'order_no',
        'member_type',
        'quantity',
        'pay_type',
        'pay_source',
        'paid',
        'pay_price',
        'refund_status',
        'refund_price',
        'refund_time',
        'member_price',
        'pay_time',
        'trade_no',
        'is_subscribe',
        'is_free',
        'is_permanent',
        'vip_day',
        'status',
        'currency',
        'purchase_date',
        'expires_date',
        'is_trial_period',
        'remark',
        'market_channel',
        'version',
        'ip',
        'region',
    ];

    public static function typeMap()
    {
        return [
            self::TYPE_SINGLE_PURCHASE => '单次购买',
            self::TYPE_SUBSCRIBE => '自动续费',
            self::TYPE_FREE => '免费赠送',
        ];
    }

    public static function payTypeMap()
    {
        return [
            'apple' => '苹果支付',
            'google' => '谷歌支付',
            'wechat' => '微信支付',
            'alipay' => '支付宝',
        ];
    }

    // 会员类型
    public static function memberTypeMap()
    {
        return [
            'day' => '天',
            'week' => '周',
            'month' => '月',
            'quarter' => '季',
            'year' => '年',
        ];
    }

    // 支付状态
    public static function payStatusMap()
    {
        return [
            'unpaid' => '未支付',
            'payment_failed' => '支付失败',
            'closed' => '已关闭',
            'paid' => '已支付',
        ];
    }

    // 支付状态
    public static function payStatusColorMap()
    {
        return [
            'unpaid' => 'default',
            'payment_failed' => 'error',
            'closed' => 'default',
            'paid' => 'success',
        ];
    }

    public static function refundStatusMap()
    {
        return [
            self::REFUND_STATUS_NONE => '未退款',
            self::REFUND_STATUS_PARTIAL => '部分退款',
            self::REFUND_STATUS_REFUNDED => '已退款',
        ];
    }

    public static function refundStatusColorMap()
    {
        return [
            self::REFUND_STATUS_NONE => 'default',
            self::REFUND_STATUS_PARTIAL => 'warning',
            self::REFUND_STATUS_REFUNDED => 'red',
        ];
    }

    // 会员状态
    public static function memberStatusMap()
    {
        return [
            'not_ordered' => '未订购',
            'trial' => '试用中',
            self::MEMBER_STATUS_ACTIVE => '有效',
            self::MEMBER_STATUS_EXPIRED => '已过期',
        ];
    }

    public static function memberStatusColorMap()
    {
        return [
            'not_ordered' => 'default',
            self::MEMBER_STATUS_ACTIVE => 'success',
            'trial' => 'success',
            self::MEMBER_STATUS_EXPIRED => 'red',
        ];
    }

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class)->select(['id', 'phone', 'nickname', 'account', 'region']);
    }

    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(MemberProduct::class, 'product_id')->select(['id', 'name', 'pay_product_id', 'price']);
    }

    public function app(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(SystemApp::class)->select(['id', 'name']);
    }
}
