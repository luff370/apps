<?php

namespace App\Console\Commands;

use App\Models\MemberOrder;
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
            $order = WechatVirtualOrder::query()->with('memberOrder')->whereNotNull('openid')
                ->whereHas('memberOrder', fn ($orders) => $orders->where('order_no', $orderNo))->first();
            if (!$order) {
                $this->error('找不到已申请支付参数的订单');

                return self::FAILURE;
            }

            try {
                $orders->reconcile($order);
                $this->info($orderNo . ' ' . $order->memberOrder->refresh()->pay_status);

                return self::SUCCESS;
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $deadline = microtime(true) + 40;
        $due = WechatVirtualOrder::query()->with('memberOrder')->whereHas('memberOrder')
            ->where('next_check_at', '<=', now())->orderBy('next_check_at')->limit(50)->get();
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
                Log::warning('微信虚拟支付查单失败', ['member_order_id' => $order->member_order_id, 'error' => $exception->getMessage()]);
            } finally {
                WechatVirtualOrder::query()->whereKey($order->id)->where('signed_at', '<', now()->subDay())
                    ->whereHas('memberOrder', fn ($orders) => $orders->where('pay_status', MemberOrder::PAY_STATUS_UNPAID))
                    ->update(['next_check_at' => null]);
            }
        }

        return self::SUCCESS;
    }
}
