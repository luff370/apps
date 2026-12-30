<?php

namespace App\Services\Order;

use Carbon\Carbon;
use App\Models\User;
use App\Services\Service;
use App\Models\MemberOrder;
use App\Exceptions\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService extends Service
{
    /**
     * @throws ApiException
     */
    public function paySuccessful($orderNo, $tradeNo, $amount, $payment): void
    {
        Log::info("支付成功，更改订单状态", ['orderNo' => $orderNo, 'tradeNo' => $tradeNo, 'amount' => $amount]);

        try {
            DB::transaction(function () use ($orderNo, $tradeNo, $amount, $payment) {
                $order = MemberOrder::query()->where('order_no', $orderNo)->lockForUpdate()->first();
                if (!$order) {
                    throw new ApiException('订单获取失败');
                }
                if ($order->pay_source === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL
                    || $payment['pay_type'] === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
                    throw new ApiException('支付渠道与订单不匹配');
                }
                if ((int) ($payment['business_app_id'] ?? 0) !== (int) $order->app_id
                    || empty($payment['mch_id']) || empty($tradeNo)) {
                    throw new ApiException('支付应用或商户与订单不一致');
                }
                if (!is_numeric($amount) || $amount <= 0 || round($amount * 100) !== round($order->member_price * 100)) {
                    throw new ApiException('支付金额与订单不一致');
                }
                // 同一笔通知重试直接确认。另一笔成功流水可能代表双扣，只告警并交由对账处理，不能重复发会员。
                if ($order->pay_status === MemberOrder::PAY_STATUS_PAID) {
                    if ((string) $tradeNo !== (string) $order->trade_no
                        || (string) $order->mch_id !== (string) $payment['mch_id']
                        || $order->pay_type !== $payment['pay_channel']) {
                        Log::critical('同一订单收到不同支付流水', [
                            'order_no' => $orderNo, 'paid_trade_no' => $order->trade_no, 'trade_no' => $tradeNo,
                            'paid_mch_id' => $order->mch_id, 'mch_id' => $payment['mch_id'],
                            'paid_channel' => $order->pay_type, 'channel' => $payment['pay_channel'],
                        ]);
                        throw new ApiException('支付流水与已支付订单不一致');
                    }
                    return;
                }
                // 切换渠道后，先前商户的成功通知仍可能先到。
                if ($order->mch_id && (string) $order->mch_id !== (string) $payment['mch_id']) {
                    Log::warning('订单切换商户后收到原渠道通知', [
                        'order_no' => $orderNo, 'trade_no' => $tradeNo,
                        'last_mch_id' => $order->mch_id, 'mch_id' => $payment['mch_id'],
                    ]);
                }
                $order->mch_id = $payment['mch_id'];
                $order->pay_type = $payment['pay_channel'];
                $order->pay_source = $payment['pay_type'];
                $this->recordPayment($order, $tradeNo, $amount);
            });
        } catch (\Exception $exception) {
            Log::error('会员订单支付成功回调处理失败：' . $exception->getMessage());
            throw new ApiException($exception->getMessage());
        }
    }

    /**
     * 调用方在事务内锁定订单、校验支付渠道和支付状态后记账。
     *
     * @throws ApiException
     */
    public function recordPayment(MemberOrder $order, $tradeNo, $amount): void
    {
        $member = User::query()->where('id', $order->user_id)->lockForUpdate()->first();
        if (!$member || (int) $member->app_id !== (int) $order->app_id || $member->is_del) {
            throw new ApiException('用户信息获取失败');
        }

        $order->trade_no = $tradeNo;
        $order->pay_status = MemberOrder::PAY_STATUS_PAID;
        $order->member_status = MemberOrder::MEMBER_STATUS_ACTIVE;
        $order->pay_price = $amount;
        $order->pay_time = time();
        $order->save();

        $overdueTime = today()->endOfDay();
        if ($member['is_vip'] == 1) {
            $overdueTime = Carbon::parse($member['overdue_time']);
        }

        switch ($order['member_type']) {
            case 'year':
                $overdueTime = $overdueTime->addYears($order['quantity']);
                break;
            case 'quarter':
                $overdueTime = $overdueTime->addMonths($order['quantity'] * 3);
                break;
            case 'month':
                $overdueTime = $overdueTime->addMonths($order['quantity']);
                break;
            case 'week':
                $overdueTime = $overdueTime->addWeeks($order['quantity']);
                break;
            case 'day':
                $overdueTime = $overdueTime->addDays($order['quantity']);
                break;
        }
        $member->is_vip = 1;
        $member->vip_type = 1;
        $member->overdue_time = $overdueTime->unix();
        $member->expires_date = $overdueTime->toDateTimeString();
        $member->save();

        Log::info('会员订单支付成功回调处理成功', ['order_no' => $order->order_no]);
    }
}
