<?php

namespace App\Services\Order;

use App\Exceptions\ApiException;
use App\Models\MemberOrder;
use App\Models\MemberProduct;
use App\Models\User;
use App\Support\Services\Payment;
use App\Support\Services\WechatMiniSession;
use App\Support\Services\WechatVirtualPay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WechatVirtualOrderService
{
    private const ORDER_NUMBER_LENGTH = 20;

    public function __construct(
        private WechatVirtualPay $wechat,
        private MemberOrderService $memberOrders,
        private PaymentService $payments
    ) {
    }

    public function create(int $appId, int $userId, int $productId, ?string $requestId): MemberOrder
    {
        $identity = ['app_id' => $appId, 'user_id' => $userId];
        $request = $identity + ['wechat_virtual_request_id' => $requestId];
        $existing = $requestId === null ? null : MemberOrder::query()->where($request)->first();
        if ($existing) {
            return $this->checkRequestProduct($existing, $productId);
        }

        $app = $this->wechat->app($appId);
        $env = $app['env'] ?? 0;
        $this->wechat->appKey($app, $env);
        $product = MemberProduct::query()->where('app_id', $appId)->where('is_enable', 1)->find($productId);
        if (!$product || $product->is_subscribe || !$product->wechat_virtual_product_id) {
            throw new ApiException('该商品未开通微信虚拟支付单次购买');
        }
        if ($this->amountInFen($product->price) < 1) {
            throw new ApiException('商品金额无效');
        }

        $entitlement = $product->wechat_virtual_entitlement;
        if ($entitlement === null
            && (!isset(MemberOrder::memberTypeMap()[$product->validity_type]) || $product->validity < 1)) {
            throw new ApiException('会员商品有效期配置错误');
        }

        $orderNo = 'V' . substr(bin2hex(random_bytes(10)), 0, self::ORDER_NUMBER_LENGTH - 1);
        $attributes = $this->memberOrders->orderAttributes($product, $userId, $orderNo) + [
            'pay_type' => Payment::PAY_CHANNEL_WX,
            'pay_source' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
            'currency' => 'CNY',
            'wechat_virtual_mini_app_id' => $app['mini_app_id'],
            'wechat_virtual_offer_id' => (string) $app['offer_id'],
            'wechat_virtual_env' => $env,
            'wechat_virtual_product_id' => $product->wechat_virtual_product_id,
            'wechat_virtual_entitlement' => $entitlement,
        ];
        if ($entitlement !== null) {
            $attributes['member_type'] = '';
            $attributes['quantity'] = 0;
            $attributes['is_permanent'] = 0;
        }

        return DB::transaction(function () use ($identity, $request, $requestId, $productId, $env, $entitlement, $attributes) {
            $user = User::query()->where('app_id', $identity['app_id'])->where('is_del', false)
                ->lockForUpdate()->find($identity['user_id']);
            if (!$user) {
                throw new ApiException('用户不属于当前应用或已注销');
            }
            if ($requestId !== null && ($order = MemberOrder::query()->where($request)->first())) {
                return $this->checkRequestProduct($order, $productId);
            }

            if ($entitlement !== null) {
                $orders = $this->lightPackOrders($identity['app_id'], $identity['user_id'], $env)
                    ->where('wechat_virtual_entitlement', $entitlement);
                if ((clone $orders)->where('pay_status', MemberOrder::PAY_STATUS_PAID)
                    ->where('refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)->exists()) {
                    throw new ApiException('该光色包已购买');
                }
                if ($order = $orders->where('pay_status', MemberOrder::PAY_STATUS_UNPAID)->first()) {
                    return $order;
                }
            }

            $order = MemberOrder::query()->make($request + $attributes);
            $order->pay_status = MemberOrder::PAY_STATUS_UNPAID;
            $order->save();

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
        $app = $this->wechat->appForOrder($order);

        return WechatMiniSession::urlLink(
            $order->wechat_virtual_mini_app_id,
            $app['mini_app_secret'],
            $order->order_no,
            $version,
            ['payment_token' => $this->newPaymentToken($order)]
        );
    }

    public function prepay(MemberOrder $order, string $code): array
    {
        $this->assertPending($order);
        $app = $this->wechat->appForOrder($order);
        $this->wechat->appKey($app, $order->wechat_virtual_env);
        $session = WechatMiniSession::exchangeCode($order->wechat_virtual_mini_app_id, $app['mini_app_secret'], $code);
        if (!is_string($session['session_key']) || $session['session_key'] === '') {
            throw new ApiException('微信登录未返回支付会话，请重新登录');
        }

        return DB::transaction(function () use ($order, $session) {
            $locked = $this->lock($order);
            $this->assertPending($locked);
            if ($locked->wechat_virtual_openid !== null && $locked->wechat_virtual_openid !== $session['openid']) {
                throw new ApiException('订单已绑定其他微信用户');
            }
            if ($locked->wechat_virtual_entitlement !== null &&
                $this->lightPackOrders($locked->app_id, $locked->user_id, $locked->wechat_virtual_env)
                    ->where('pay_status', MemberOrder::PAY_STATUS_PAID)
                    ->where('refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)
                    ->where('wechat_virtual_entitlement', $locked->wechat_virtual_entitlement)->exists()) {
                throw new ApiException('该光色包已购买');
            }

            $data = $this->wechat->paymentData($locked, $session['session_key']);
            $locked->wechat_virtual_openid = $session['openid'];
            $locked->wechat_virtual_signed_at = now();
            $locked->wechat_virtual_next_check_at ??= now()->addMinutes(5);
            $locked->save();

            return $data;
        });
    }

    public function entitlements(int $appId, int $userId): array
    {
        $env = config("wechat_virtual_pay.apps.{$appId}.env", 0);

        return $this->lightPackOrders($appId, $userId, app()->isProduction() ? 0 : $env)
            ->where('pay_status', MemberOrder::PAY_STATUS_PAID)->where('refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)
            ->distinct()->pluck('wechat_virtual_entitlement')->all();
    }

    public function deliverFromPush(string $miniAppId, array $event): void
    {
        if (!is_string($event['OutTradeNo'] ?? null)) {
            throw new ApiException('虚拟支付发货通知缺少订单号');
        }
        $order = MemberOrder::query()->where([
            'wechat_virtual_mini_app_id' => $miniAppId,
            'order_no' => $event['OutTradeNo'],
        ])->first();
        $goods = $event['GoodsInfo'] ?? [];
        if (!$order || $order->wechat_virtual_openid === null || $order->wechat_virtual_openid !== ($event['OpenId'] ?? null)
            || $order->wechat_virtual_env !== ($event['Env'] ?? null) || $order->wechat_virtual_product_id !== ($goods['ProductId'] ?? null)
            || ($goods['Quantity'] ?? null) !== 1
            || (isset($goods['Attach']) && $goods['Attach'] !== $order->order_no)) {
            throw new ApiException('虚拟支付发货通知与订单不匹配');
        }

        $transactionId = $event['WeChatPayInfo']['TransactionId'] ?? null;
        $this->fulfill($order, $goods['OrigPrice'] ?? null, $goods['ActualPrice'] ?? null, $transactionId, true);
    }

    public function reconcile(MemberOrder $order): void
    {
        if ($order->wechat_virtual_openid === null || $order->pay_status === MemberOrder::PAY_STATUS_CLOSED) {
            return;
        }

        $remote = $this->wechat->queryOrder($order);
        if (($remote['order_id'] ?? null) !== $order->order_no
            || !is_int($remote['status'] ?? null)) {
            throw new ApiException('微信虚拟支付查单结果与本地订单不匹配');
        }

        $status = $remote['status'];
        if (in_array($status, [2, 3, 4], true) && in_array($remote['order_type'] ?? null, [0, 7], true)) {
            $this->fulfill(
                $order,
                $remote['order_fee'] ?? null,
                $remote['paid_fee'] ?? null,
                $remote['wxpay_order_id'] ?? $remote['wx_order_id'] ?? null,
                $status === 4
            );
            if ($status === 2) {
                $this->wechat->confirmDelivery($order);
                $this->stopChecking($order);
            }
        } elseif (in_array($status, [5, 6, 8], true)) {
            MemberOrder::query()->whereKey($order->id)->where('pay_status', MemberOrder::PAY_STATUS_UNPAID)
                ->update(['pay_status' => MemberOrder::PAY_STATUS_CLOSED, 'wechat_virtual_next_check_at' => null]);
            $this->stopChecking($order);
        }
    }

    private function fulfill(
        MemberOrder $order,
        mixed $originalAmount,
        mixed $paidAmount,
        ?string $transactionId,
        bool $acknowledged
    ): void {
        if (!is_int($originalAmount) || $originalAmount !== $this->amountInFen($order->member_price)
            || !is_int($paidAmount) || $paidAmount < 0 || $paidAmount > $originalAmount) {
            throw new ApiException('微信虚拟支付金额与订单不匹配');
        }
        if (app()->isProduction() && $order->wechat_virtual_env !== 0) {
            throw new ApiException('生产环境不处理沙箱订单');
        }

        DB::transaction(function () use ($order, $paidAmount, $transactionId, $acknowledged) {
            $locked = $this->lock($order);
            if ($locked->pay_status === MemberOrder::PAY_STATUS_CLOSED) {
                throw new ApiException('虚拟支付订单已关闭');
            }
            if ($locked->pay_status !== MemberOrder::PAY_STATUS_PAID) {
                $this->payments->paySuccessful(
                    $locked->order_no,
                    $transactionId ?: $locked->order_no,
                    $paidAmount / 100,
                    [
                        'mch_id' => $locked->wechat_virtual_offer_id,
                        'pay_channel' => Payment::PAY_CHANNEL_WX,
                        'pay_type' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
                    ]
                );
            } elseif ($this->amountInFen($locked->pay_price) !== $paidAmount) {
                throw new ApiException('微信虚拟支付实付金额不一致');
            }

            if ($acknowledged) {
                $locked->wechat_virtual_next_check_at = null;
            }
            $locked->save();
        }, 3);
    }

    private function stopChecking(MemberOrder $order): void
    {
        MemberOrder::query()->whereKey($order->id)->update(['wechat_virtual_next_check_at' => null]);
    }

    private function lock(MemberOrder $order): MemberOrder
    {
        return MemberOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    private function lightPackOrders(int $appId, int $userId, int $env): Builder
    {
        return MemberOrder::query()->where([
            'app_id' => $appId,
            'user_id' => $userId,
            'wechat_virtual_env' => $env,
            'pay_source' => MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL,
        ])->whereNotNull('wechat_virtual_entitlement');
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
