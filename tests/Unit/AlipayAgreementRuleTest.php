<?php

namespace Tests\Unit;

use App\Models\MemberProduct;
use App\Services\Order\AlipayAgreementService;
use App\Services\Order\PaymentService;
use Carbon\Carbon;
use Tests\TestCase;

class AlipayAgreementRuleTest extends TestCase
{
    private function service(): AlipayAgreementService
    {
        return new AlipayAgreementService($this->createMock(PaymentService::class));
    }

    public function test_month_cycle_maps_to_alipay_month_period(): void
    {
        $product = new MemberProduct(['pay_cycle' => 'month', 'pay_cycle_val' => 1]);

        $this->assertSame(['period_type' => 'MONTH', 'period' => 1], $this->service()->periodRule($product));
    }

    public function test_week_cycle_maps_to_seven_days(): void
    {
        $product = new MemberProduct(['pay_cycle' => 'week', 'pay_cycle_val' => 1]);

        $this->assertSame(['period_type' => 'DAY', 'period' => 7], $this->service()->periodRule($product));
    }

    public function test_month_execute_date_never_lands_after_the_28th(): void
    {
        $date = $this->service()->executeDate('MONTH', 1, Carbon::parse('2026-01-31'));

        $this->assertSame('2026-02-28', $date);
    }

    public function test_first_payment_below_one_third_of_renewal_is_rejected(): void
    {
        $this->expectExceptionMessage('首期支付金额不能低于续费金额的三分之一');

        $this->service()->assertAmounts(0.01, 29);
    }

    public function test_renewal_amount_prefers_renewal_price(): void
    {
        $product = new MemberProduct(['price' => 19, 'renewal_price' => 29]);

        $this->assertSame(29.0, $this->service()->renewalAmount($product));
    }
}
