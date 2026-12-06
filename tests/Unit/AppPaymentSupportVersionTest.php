<?php

namespace Tests\Unit;

use App\Models\AppPayment;
use Tests\TestCase;

class AppPaymentSupportVersionTest extends TestCase
{
    public function test_empty_support_version_is_visible_to_every_client(): void
    {
        $this->assertTrue(AppPayment::visibleForVersion(null, '1.0'));
        $this->assertTrue(AppPayment::visibleForVersion('', ''));
    }

    public function test_client_at_or_above_the_support_version_can_see_the_channel(): void
    {
        $this->assertTrue(AppPayment::visibleForVersion('6.5', '6.5'));
        $this->assertTrue(AppPayment::visibleForVersion('6.5', '6.5.1'));
        $this->assertTrue(AppPayment::visibleForVersion('6.5', 'v10.0'));
    }

    public function test_client_below_the_support_version_cannot_see_the_channel(): void
    {
        $this->assertFalse(AppPayment::visibleForVersion('6.5', '6.4'));
        $this->assertFalse(AppPayment::visibleForVersion('6.5', '6.4.9'));
        $this->assertFalse(AppPayment::visibleForVersion('6.5', ''));
    }
}
