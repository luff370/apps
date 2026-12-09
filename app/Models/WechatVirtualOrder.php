<?php

namespace App\Models;

class WechatVirtualOrder extends BaseModel
{
    public const ORDER_NUMBER_LENGTH = 20;

    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const CLOSED = 'closed';

    protected $attributes = ['status' => self::PENDING];

    protected $fillable = [
        'app_id',
        'user_id',
        'product_id',
        'request_id',
        'order_no',
        'mini_app_id',
        'offer_id',
        'env',
        'wechat_product_id',
        'product_name',
        'amount',
        'entitlement',
        'member_order',
    ];

    protected $casts = [
        'app_id' => 'integer',
        'user_id' => 'integer',
        'product_id' => 'integer',
        'env' => 'integer',
        'amount' => 'integer',
        'member_order' => 'array',
        'paid_amount' => 'integer',
        'paid_at' => 'datetime',
        'signed_at' => 'datetime',
        'next_check_at' => 'datetime',
    ];
}
