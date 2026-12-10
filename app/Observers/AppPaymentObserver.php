<?php

namespace App\Observers;

use App\Models\AppPayment;

class AppPaymentObserver
{
    /**
     * Handle the AppPayment "created" event.
     */
    public function created(AppPayment $appPayment): void
    {
        $this->setNotifyUrl($appPayment);
    }

    /**
     * Handle the AppPayment "updated" event.
     */
    public function updated(AppPayment $appPayment): void
    {
        $this->setNotifyUrl($appPayment);
    }

    private function setNotifyUrl(AppPayment $appPayment): void
    {
        $appPayment->notify_url = $appPayment->pay_type === AppPayment::PayTypeMiniVirtual
            ? url('/api/payment/mini/virtual/notify/' . $appPayment->pay_app_id)
            : url("/api/payment/{$appPayment->pay_channel}/{$appPayment->id}/notify");
        $appPayment->saveQuietly();
    }

    /**
     * Handle the AppPayment "deleted" event.
     */
    public function deleted(AppPayment $appPayment): void
    {
        //
    }

    /**
     * Handle the AppPayment "restored" event.
     */
    public function restored(AppPayment $appPayment): void
    {
        //
    }

    /**
     * Handle the AppPayment "force deleted" event.
     */
    public function forceDeleted(AppPayment $appPayment): void
    {
        //
    }
}
