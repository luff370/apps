<?php

namespace App\Console\Commands;

use App\Services\Order\AlipayAgreementService;
use Illuminate\Console\Command;

class AlipayAgreementRenew extends Command
{
    protected $signature = 'alipay:agreement-renew';

    protected $description = '对到期的支付宝签约协议发起续费扣款';

    public function handle(AlipayAgreementService $service): int
    {
        $result = $service->renewDueAgreements();
        $this->info(json_encode($result, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
