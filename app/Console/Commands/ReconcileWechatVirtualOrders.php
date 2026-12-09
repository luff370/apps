<?php

namespace App\Console\Commands;

use App\Models\WechatVirtualOrder;
use App\Services\Order\WechatVirtualOrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileWechatVirtualOrders extends Command
{
    protected $signature = 'wechat-virtual-pay:reconcile {--order= : 指定要查单的本地订单号}';

    protected $description = '查询微信虚拟支付订单并补发权益';

    public function handle(WechatVirtualOrderService $orders): int
    {
        $orderNo = $this->option('order');
        if ($orderNo !== null) {
            $order = WechatVirtualOrder::query()->where('order_no', $orderNo)->whereNotNull('openid')->first();
            if (!$order) {
                $this->error('找不到已申请支付参数的订单');

                return self::FAILURE;
            }

            try {
                $orders->reconcile($order);
                $this->info($orderNo . ' ' . $order->refresh()->status);

                return self::SUCCESS;
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $deadline = microtime(true) + 40;
        $due = WechatVirtualOrder::query()->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(50)->get();
        foreach ($due as $order) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $claimed = WechatVirtualOrder::query()->whereKey($order->id)->where('next_check_at', '<=', now())
                ->update(['next_check_at' => now()->addMinutes(5)]);
            if ($claimed === 0) {
                continue;
            }

            try {
                $orders->reconcile($order);
            } catch (\Throwable $exception) {
                Log::warning('微信虚拟支付查单失败', ['order_no' => $order->order_no, 'error' => $exception->getMessage()]);
            } finally {
                WechatVirtualOrder::query()->whereKey($order->id)->where('status', WechatVirtualOrder::PENDING)
                    ->where('signed_at', '<', now()->subDay())->update(['next_check_at' => null]);
            }
        }

        return self::SUCCESS;
    }
}
