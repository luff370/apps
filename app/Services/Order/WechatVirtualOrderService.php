<?php

namespace App\Services\Order;

use App\Exceptions\ApiException;
use App\Models\MemberOrder;
use App\Models\MemberProduct;
use App\Models\User;
use App\Models\WechatVirtualOrder;
use App\Support\Services\Payment;
use App\Support\Services\WechatMiniSession;
use App\Support\Services\WechatVirtualPay;
use Illuminate\Support\Facades\DB;

class WechatVirtualOrderService
{
    public function __construct(
        private WechatVirtualPay $wechat,
        private MemberOrderService $memberOrders,
        private PaymentService $payments
    ) {
    }

    public function create(int $appId, int $userId, int $productId, ?string $requestId): MemberOrder
    {
        // 重试也会签发新凭证，必须先检查当前客户端是否允许发起支付。
        $app = $this->wechat->app($appId, platform: $this->memberOrders->getPlatform() ?? 'all');
        if ($existing = $this->findRetriedOrder($appId, $userId, $requestId)) {
            return $this->checkRequestProduct($existing, $productId);
        }

        $env = $app['env'] ?? 0;
        $this->wechat->appKey($app, $env);
        $product = MemberProduct::query()->where('app_id', $appId)->where('is_enable', 1)->find($productId);
        if (!$product || $product->is_subscribe || !$product->wechat_virtual_product_id) {
            throw new ApiException('该商品未开通微信虚拟支付单次购买');
        }
        if ($this->amountInFen($product->price) < 1) {
            throw new ApiException('商品金额无效');
        }

        if (!isset(MemberOrder::memberTypeMap()[$product->validity_type]) || $product->validity < 1) {
            throw new ApiException('会员商品有效期配置错误');
        }

        $orderNo = sprintf('%d%010d', random_int(1_000_000_000, 9_999_999_999), random_int(0, 9_999_999_999));
        $attributes = $this->memberOrders->orderAttributes($product, $userId, $orderNo) + [
            'pay_type' => Payment::PAY_CHANNEL_WX,
            'pay_source' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
            'currency' => 'CNY',
        ];

        return DB::transaction(function () use ($appId, $userId, $requestId, $product, $env, $attributes) {
            $user = User::query()->where('app_id', $appId)->where('is_del', false)->lockForUpdate()->find($userId);
            if (!$user) {
                throw new ApiException('用户不属于当前应用或已注销');
            }
            if ($order = $this->findRetriedOrder($appId, $userId, $requestId)) {
                return $this->checkRequestProduct($order, $product->id);
            }

            $order = MemberOrder::query()->make($attributes);
            $order->pay_status = MemberOrder::PAY_STATUS_UNPAID;
            $order->save();
            WechatVirtualOrder::query()->create([
                'member_order_id' => $order->id,
                'request_id' => $requestId,
                'wechat_product_id' => $product->wechat_virtual_product_id,
                'env' => $env,
            ]);

            return $order;
        }, 3);
    }

    public function getOwnedOrder(int $appId, int $userId, string $orderNo): MemberOrder
    {
        $order = MemberOrder::query()->where([
            'app_id' => $appId,
            'user_id' => $userId,
            'order_no' => $orderNo,
            'pay_source' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
        ])->first();
        if (!$order) {
            throw new ApiException('订单不存在');
        }

        return $order;
    }

    public function getOrderForMiniProgram(string $orderNo, string $token): MemberOrder
    {
        [$expires] = explode('.', $token, 2);
        if (!ctype_digit($expires) || (int) $expires <= time()
            || !hash_equals($this->paymentToken($orderNo, (int) $expires), $token)) {
            throw new ApiException('支付凭证无效或已过期');
        }

        $order = MemberOrder::query()->where('order_no', $orderNo)
            ->where('pay_source', MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL)->first();
        if (!$order) {
            throw new ApiException('订单不存在');
        }

        return $order;
    }

    public function newPaymentToken(MemberOrder $order): string
    {
        return $this->paymentToken($order->order_no, now()->addHour()->timestamp);
    }

    public function urlLink(MemberOrder $order, string $version): string
    {
        $this->assertPending($order);
        $app = $this->wechat->app($order->app_id, platform: $this->memberOrders->getPlatform() ?? 'all');

        return WechatMiniSession::urlLink(
            $app['mini_app_id'],
            $app['mini_app_secret'],
            $order->order_no,
            $version,
            ['payment_token' => $this->newPaymentToken($order)]
        );
    }

    public function prepay(MemberOrder $order, string $code): array
    {
        $this->assertPending($order);
        $virtualOrder = $this->virtualOrder($order);
        $app = $this->wechat->app($order->app_id);
        $this->wechat->appKey($app, $virtualOrder->env);
        $session = WechatMiniSession::exchangeCode($app['mini_app_id'], $app['mini_app_secret'], $code);
        if (!is_string($session['session_key']) || $session['session_key'] === '') {
            throw new ApiException('微信登录未返回支付会话，请重新登录');
        }

        return DB::transaction(function () use ($order, $virtualOrder, $app, $session) {
            $locked = $this->lock($order);
            $this->assertPending($locked);
            $virtualOrder->refresh();
            if ($virtualOrder->openid !== null && $virtualOrder->openid !== $session['openid']) {
                throw new ApiException('订单已绑定其他微信用户');
            }

            $data = $this->wechat->paymentData($locked, $virtualOrder, $app, $session['session_key']);
            $virtualOrder->openid = $session['openid'];
            $virtualOrder->signed_at = now();
            $virtualOrder->next_check_at ??= now()->addMinutes(5);
            $virtualOrder->save();

            return $data;
        });
    }

    public function deliverFromPush(string $miniAppId, array $event): void
    {
        $orderNo = $event['OutTradeNo'] ?? null;
        if (!is_string($orderNo) || $orderNo === '') {
            throw new ApiException('微信虚拟支付通知缺少订单号');
        }
        $order = MemberOrder::query()->where([
            'pay_source' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
            'order_no' => $orderNo,
        ])->first();
        if (!$order) {
            throw new ApiException('微信虚拟支付通知的订单号不存在');
        }
        if ($this->wechat->app($order->app_id, includeDisabled: true)['mini_app_id'] !== $miniAppId) {
            throw new ApiException('微信虚拟支付通知的 AppID 与订单不匹配');
        }
        $virtualOrder = $this->virtualOrder($order);
        $goods = $event['GoodsInfo'] ?? [];
        if ($virtualOrder->openid === null || $virtualOrder->openid !== ($event['OpenId'] ?? null)
            || $virtualOrder->env !== ($event['Env'] ?? null)) {
            throw new ApiException('微信虚拟支付通知的付款账号或环境与订单不匹配');
        }
        if ($virtualOrder->wechat_product_id !== ($goods['ProductId'] ?? null) || ($goods['Quantity'] ?? null) !== 1) {
            throw new ApiException('微信虚拟支付通知的道具或数量与订单不匹配');
        }

        $transactionId = $event['WeChatPayInfo']['TransactionId'] ?? null;
        $this->fulfill($order, $virtualOrder, $goods['OrigPrice'] ?? null, $goods['ActualPrice'] ?? null, $transactionId, true);
    }

    public function reconcile(WechatVirtualOrder $virtualOrder): void
    {
        $order = $virtualOrder->memberOrder;
        if (!$order || $virtualOrder->openid === null || $order->pay_status === MemberOrder::PAY_STATUS_CLOSED) {
            return;
        }

        $remote = $this->wechat->queryOrder($order, $virtualOrder);
        if (($remote['order_id'] ?? null) !== $order->order_no
            || !is_int($remote['status'] ?? null)) {
            throw new ApiException('微信虚拟支付查单结果与本地订单不匹配');
        }

        $status = $remote['status'];
        if (in_array($status, [2, 3, 4], true) && in_array($remote['order_type'] ?? null, [0, 7], true)) {
            $this->fulfill(
                $order,
                $virtualOrder,
                $remote['order_fee'] ?? null,
                $remote['paid_fee'] ?? null,
                $remote['wxpay_order_id'] ?? $remote['wx_order_id'] ?? null,
                $status === 4
            );
            if ($status === 2) {
                $this->wechat->confirmDelivery($order, $virtualOrder);
                $this->stopChecking($virtualOrder);
            }
        } elseif (in_array($status, [5, 6, 8], true)) {
            MemberOrder::query()->whereKey($order->id)->where('pay_status', MemberOrder::PAY_STATUS_UNPAID)
                ->update(['pay_status' => MemberOrder::PAY_STATUS_CLOSED]);
            $this->stopChecking($virtualOrder);
        }
    }

    private function fulfill(
        MemberOrder $order,
        WechatVirtualOrder $virtualOrder,
        mixed $originalAmount,
        mixed $paidAmount,
        ?string $transactionId,
        bool $acknowledged
    ): void {
        if (app()->isProduction() && $virtualOrder->env !== 0) {
            throw new ApiException('生产环境不处理沙箱订单');
        }

        DB::transaction(function () use ($order, $virtualOrder, $originalAmount, $paidAmount, $transactionId, $acknowledged) {
            $locked = $this->lock($order);
            if ($locked->pay_source !== MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
                throw new ApiException('支付渠道与订单不匹配');
            }
            $expectedAmount = $this->amountInFen($locked->member_price);
            if ($originalAmount !== $expectedAmount || !is_int($paidAmount) || $paidAmount < 0 || $paidAmount > $expectedAmount) {
                throw new ApiException("微信虚拟支付金额与订单不匹配，订单金额 {$expectedAmount} 分");
            }
            if ($locked->pay_status === MemberOrder::PAY_STATUS_CLOSED) {
                throw new ApiException('虚拟支付订单已关闭');
            }
            if ($locked->pay_status !== MemberOrder::PAY_STATUS_PAID) {
                $locked->paid = true;
                $this->payments->recordPayment($locked, $transactionId ?: $locked->order_no, $paidAmount / 100);
            } elseif ($this->amountInFen($locked->pay_price) !== $paidAmount) {
                throw new ApiException('微信虚拟支付实付金额不一致');
            }

            if ($acknowledged) {
                $this->stopChecking($virtualOrder);
            }
        }, 3);
    }

    private function stopChecking(WechatVirtualOrder $virtualOrder): void
    {
        WechatVirtualOrder::query()->whereKey($virtualOrder->id)->update(['next_check_at' => null]);
    }

    private function lock(MemberOrder $order): MemberOrder
    {
        return MemberOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    private function virtualOrder(MemberOrder $order): WechatVirtualOrder
    {
        $virtualOrder = WechatVirtualOrder::query()->where('member_order_id', $order->id)->first();
        if (!$virtualOrder) {
            throw new ApiException('微信虚拟支付信息不存在');
        }

        return $virtualOrder;
    }

    private function findRetriedOrder(int $appId, int $userId, ?string $requestId): ?MemberOrder
    {
        if ($requestId === null) {
            return null;
        }

        return WechatVirtualOrder::query()->where('request_id', $requestId)
            ->whereHas('memberOrder', fn ($orders) => $orders->where(['app_id' => $appId, 'user_id' => $userId]))
            ->first()?->memberOrder;
    }

    private function amountInFen(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function assertPending(MemberOrder $order): void
    {
        if ($order->pay_status !== MemberOrder::PAY_STATUS_UNPAID) {
            throw new ApiException('订单已支付或已关闭');
        }
    }

    private function checkRequestProduct(MemberOrder $order, int $productId): MemberOrder
    {
        if ($order->product_id !== $productId) {
            throw new ApiException('同一请求编号不能用于不同商品');
        }

        return $order;
    }

    private function paymentToken(string $orderNo, int $expires): string
    {
        return $expires . '.' . hash_hmac('sha256', "wechat_virtual_pay|{$orderNo}|{$expires}", app('encrypter')->getKey());
    }
}
