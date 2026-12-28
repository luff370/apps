<?php

namespace App\Models;

/**
 * 支付宝商家扣款协议。一个用户在一个业务应用下同时只保留一份生效协议。
 */
class AlipayAgreement extends BaseModel
{
    protected $table = 'alipay_agreements';

    /** 已发起支付并签约，尚未收到签约成功通知。 */
    public const STATUS_PENDING = 'pending';

    /** 签约成功，可以按 next_deduct_date 扣款。 */
    public const STATUS_NORMAL = 'normal';

    /** 已解约。已支付的会员时长保留到原到期日，不再扣下一期。 */
    public const STATUS_UNSIGN = 'unsign';

    protected $casts = [
        'app_id' => 'int',
        'user_id' => 'int',
        'product_id' => 'int',
        'payment_id' => 'int',
        'period' => 'int',
        'single_amount' => 'float',
        'renewal_amount' => 'float',
        'next_deduct_date' => 'date',
        'signed_at' => 'datetime',
        'unsigned_at' => 'datetime',
    ];

    protected $fillable = [
        'app_id',
        'user_id',
        'product_id',
        'payment_id',
        'alipay_app_id',
        'first_order_no',
        'renew_order_no',
        'last_advanced_order_no',
        'external_agreement_no',
        'agreement_no',
        'sign_scene',
        'period_type',
        'period',
        'single_amount',
        'renewal_amount',
        'status',
        'alipay_user_id',
        'next_deduct_date',
        'signed_at',
        'unsigned_at',
        'last_error',
    ];
}
