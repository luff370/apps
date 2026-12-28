<?php

namespace App\Console\Commands;

use App\Services\Order\AlipayAgreementService;
use Illuminate\Console\Command;

class AlipayAgreementRenew extends Command
{
    protected $signature = 'alipay:agreement-renew';

    protected $description = 'Deduct due Alipay auto-renew agreements';

    public function handle(AlipayAgreementService $service): int
    {
        $result = $service->renewDueAgreements();
        $this->info(json_encode($result, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
