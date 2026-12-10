<?php

namespace App\Console\Commands;

use App\Models\MemberOrder;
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
            $order = MemberOrder::query()->where('order_no', $orderNo)->whereNotNull('wechat_virtual_openid')->first();
            if (!$order) {
                $this->error('找不到已申请支付参数的订单');

                return self::FAILURE;
            }

            try {
                $orders->reconcile($order);
                $this->info($orderNo . ' ' . $order->refresh()->pay_status);

                return self::SUCCESS;
            } catch (\Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $deadline = microtime(true) + 40;
        $due = MemberOrder::query()->where('wechat_virtual_next_check_at', '<=', now())->orderBy('wechat_virtual_next_check_at')->limit(50)->get();
        foreach ($due as $order) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $claimed = MemberOrder::query()->whereKey($order->id)->where('wechat_virtual_next_check_at', '<=', now())
                ->update(['wechat_virtual_next_check_at' => now()->addMinutes(5)]);
            if ($claimed === 0) {
                continue;
            }

            try {
                $orders->reconcile($order);
            } catch (\Throwable $exception) {
                Log::warning('微信虚拟支付查单失败', ['order_no' => $order->order_no, 'error' => $exception->getMessage()]);
            } finally {
                MemberOrder::query()->whereKey($order->id)->where('pay_status', MemberOrder::PAY_STATUS_UNPAID)
                    ->where('wechat_virtual_signed_at', '<', now()->subDay())->update(['wechat_virtual_next_check_at' => null]);
            }
        }

        return self::SUCCESS;
    }
}
