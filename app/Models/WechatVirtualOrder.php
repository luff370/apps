<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WechatVirtualOrder extends BaseModel
{
    public $timestamps = false;

    protected $fillable = ['member_order_id', 'request_id', 'wechat_product_id', 'env'];

    protected $casts = [
        'env' => 'int',
        'signed_at' => 'datetime',
        'next_check_at' => 'datetime',
    ];

    public function memberOrder(): BelongsTo
    {
        return $this->belongsTo(MemberOrder::class);
    }
}
