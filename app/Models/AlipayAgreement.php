<?php

namespace App\Models;

class AlipayAgreement extends BaseModel
{
    protected $table = 'alipay_agreements';

    public const STATUS_PENDING = 'pending';

    public const STATUS_NORMAL = 'normal';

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
