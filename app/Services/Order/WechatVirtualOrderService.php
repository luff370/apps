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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WechatVirtualOrderService
{
    public function __construct(
        private WechatVirtualPay $wechat,
        private MemberOrderService $memberOrders,
        private PaymentService $payments
    ) {
    }

    public function create(int $appId, int $userId, int $productId, string $requestId): WechatVirtualOrder
    {
        $request = ['app_id' => $appId, 'user_id' => $userId, 'request_id' => $requestId];
        $existing = WechatVirtualOrder::query()->where($request)->first();
        if ($existing) {
            return $this->checkRequestProduct($existing, $productId);
        }

        $app = $this->wechat->app($appId);
        $env = $app['env'] ?? 0;
        $this->wechat->appKey($app, $env);
        $sku = $app['products'][$productId] ?? [];
        $kind = $sku['kind'] ?? null;
        $entitlement = $sku['entitlement'] ?? null;
        if (!in_array($kind, ['member', 'light_pack'], true) || empty($sku['product_id'])
            || ($kind === 'light_pack' && empty($entitlement))) {
            throw new ApiException('该商品未开通微信虚拟支付');
        }

        $product = MemberProduct::query()->where('app_id', $appId)->where('is_enable', 1)->find($productId);
        if (!$product || $product->is_subscribe) {
            throw new ApiException('该商品不可通过微信虚拟支付单次购买');
        }

        $amount = (int) round($product->price * 100);
        if ($amount < 1) {
            throw new ApiException('商品金额无效');
        }

        $orderNo = 'V' . substr(bin2hex(random_bytes(10)), 0, WechatVirtualOrder::ORDER_NUMBER_LENGTH - 1);
        $memberOrder = null;
        if ($kind === 'member') {
            if (!isset(MemberOrder::memberTypeMap()[$product->validity_type]) || $product->validity < 1) {
                throw new ApiException('会员商品有效期配置错误');
            }

            $memberOrder = $this->memberOrders->orderAttributes($product, $userId, $orderNo);
            $entitlement = null;
        }

        $attributes = [
            'order_no' => $orderNo,
            'product_id' => $productId,
            'mini_app_id' => $app['mini_app_id'],
            'offer_id' => (string) $app['offer_id'],
            'env' => $env,
            'wechat_product_id' => $sku['product_id'],
            'product_name' => $product->name,
            'amount' => $amount,
            'entitlement' => $entitlement,
            'member_order' => $memberOrder,
        ];

        return DB::transaction(function () use ($appId, $userId, $productId, $request, $attributes) {
            $user = User::query()->where('app_id', $appId)->where('is_del', false)->lockForUpdate()->find($userId);
            if (!$user) {
                throw new ApiException('用户不属于当前应用或已注销');
            }
            $order = WechatVirtualOrder::query()->where($request)->first();
            if ($order) {
                return $this->checkRequestProduct($order, $productId);
            }

            if ($attributes['entitlement'] !== null) {
                $order = WechatVirtualOrder::query()->where([
                    'app_id' => $appId,
                    'user_id' => $userId,
                    'env' => $attributes['env'],
                    'entitlement' => $attributes['entitlement'],
                ])->whereIn('status', [WechatVirtualOrder::PENDING, WechatVirtualOrder::PAID])->first();
                if ($order?->status === WechatVirtualOrder::PAID) {
                    throw new ApiException('该光色包已购买');
                }
                if ($order) {
                    return $order;
                }
            }

            return WechatVirtualOrder::query()->create($request + $attributes);
        }, 3);
    }

    public function getOwnedOrder(int $appId, int $userId, string $orderNo): WechatVirtualOrder
    {
        $order = WechatVirtualOrder::query()->where([
            'app_id' => $appId,
            'user_id' => $userId,
            'order_no' => $orderNo,
        ])->first();
        if (!$order) {
            throw new ApiException('订单不存在');
        }

        return $order;
    }

    public function getOrderForMiniProgram(string $orderNo, string $token): WechatVirtualOrder
    {
        [$expires] = explode('.', $token, 2);
        if (!ctype_digit($expires) || (int) $expires <= time()
            || !hash_equals($this->paymentToken($orderNo, (int) $expires), $token)) {
            throw new ApiException('支付凭证无效或已过期');
        }

        $order = WechatVirtualOrder::query()->where('order_no', $orderNo)->first();
        if (!$order) {
            throw new ApiException('订单不存在');
        }

        return $order;
    }

    public function newPaymentToken(WechatVirtualOrder $order): string
    {
        return $this->paymentToken($order->order_no, now()->addHour()->timestamp);
    }

    public function urlLink(WechatVirtualOrder $order, string $version): string
    {
        $this->assertPending($order);
        $app = $this->wechat->appForOrder($order);

        return WechatMiniSession::urlLink(
            $order->mini_app_id,
            $app['mini_app_secret'],
            $order->order_no,
            $version,
            ['payment_token' => $this->newPaymentToken($order)]
        );
    }

    public function prepay(WechatVirtualOrder $order, string $code): array
    {
        $this->assertPending($order);
        $app = $this->wechat->appForOrder($order);
        $this->wechat->appKey($app, $order->env);
        $session = WechatMiniSession::exchangeCode($order->mini_app_id, $app['mini_app_secret'], $code);
        if (!is_string($session['session_key']) || $session['session_key'] === '') {
            throw new ApiException('微信登录未返回支付会话，请重新登录');
        }

        return DB::transaction(function () use ($order, $session) {
            $locked = $this->lock($order);
            $this->assertPending($locked);
            if ($locked->openid !== null && $locked->openid !== $session['openid']) {
                throw new ApiException('订单已绑定其他微信用户');
            }
            if ($locked->entitlement !== null &&
                $this->entitledOrders($locked->app_id, $locked->user_id, $locked->env)
                    ->where('entitlement', $locked->entitlement)->exists()) {
                throw new ApiException('该光色包已购买');
            }

            $data = $this->wechat->paymentData($locked, $session['session_key']);
            $locked->openid = $session['openid'];
            $locked->signed_at = now();
            $locked->next_check_at ??= now()->addMinutes(5);
            $locked->save();

            return $data;
        });
    }

    public function entitlements(int $appId, int $userId): array
    {
        $env = config("wechat_virtual_pay.apps.{$appId}.env", 0);

        return $this->entitledOrders($appId, $userId, app()->isProduction() ? 0 : $env)
            ->distinct()->pluck('entitlement')->all();
    }

    public function deliverFromPush(string $miniAppId, array $event): void
    {
        if (!is_string($event['OutTradeNo'] ?? null)) {
            throw new ApiException('虚拟支付发货通知缺少订单号');
        }
        $order = WechatVirtualOrder::query()->where([
            'mini_app_id' => $miniAppId,
            'order_no' => $event['OutTradeNo'],
        ])->first();
        $goods = $event['GoodsInfo'] ?? [];
        if (!$order || $order->openid === null || $order->openid !== ($event['OpenId'] ?? null)
            || $order->env !== ($event['Env'] ?? null) || $order->wechat_product_id !== ($goods['ProductId'] ?? null)
            || ($goods['Quantity'] ?? null) !== 1
            || (isset($goods['Attach']) && $goods['Attach'] !== $order->order_no)) {
            throw new ApiException('虚拟支付发货通知与订单不匹配');
        }

        $transactionId = $event['WeChatPayInfo']['TransactionId'] ?? null;
        $this->fulfill($order, $goods['OrigPrice'] ?? null, $goods['ActualPrice'] ?? null, $transactionId, true);
    }

    public function reconcile(WechatVirtualOrder $order): void
    {
        if ($order->openid === null || $order->status === WechatVirtualOrder::CLOSED) {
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
            WechatVirtualOrder::query()->whereKey($order->id)->where('status', WechatVirtualOrder::PENDING)
                ->update(['status' => WechatVirtualOrder::CLOSED, 'next_check_at' => null]);
            $this->stopChecking($order);
        }
    }

    private function fulfill(
        WechatVirtualOrder $order,
        mixed $originalAmount,
        mixed $paidAmount,
        ?string $transactionId,
        bool $acknowledged
    ): void {
        if (!is_int($originalAmount) || $originalAmount !== $order->amount
            || !is_int($paidAmount) || $paidAmount < 0 || $paidAmount > $originalAmount) {
            throw new ApiException('微信虚拟支付金额与订单不匹配');
        }
        if (app()->isProduction() && $order->env !== 0) {
            throw new ApiException('生产环境不处理沙箱订单');
        }

        DB::transaction(function () use ($order, $paidAmount, $transactionId, $acknowledged) {
            $locked = $this->lock($order);
            if ($locked->status === WechatVirtualOrder::CLOSED) {
                throw new ApiException('虚拟支付订单已关闭');
            }
            if ($locked->status !== WechatVirtualOrder::PAID) {
                if ($locked->member_order !== null) {
                    MemberOrder::query()->create($locked->member_order + ['paid' => true, 'currency' => 'CNY']);
                    $this->payments->paySuccessful(
                        $locked->order_no,
                        $transactionId ?: $locked->order_no,
                        $paidAmount / 100,
                        ['mch_id' => $locked->offer_id, 'pay_channel' => Payment::PAY_CHANNEL_WX, 'pay_type' => 'mini_virtual']
                    );
                }

                $locked->status = WechatVirtualOrder::PAID;
                $locked->paid_at = now();
                $locked->paid_amount = $paidAmount;
                $locked->transaction_id = $transactionId ?: null;
            } elseif ($locked->paid_amount !== $paidAmount) {
                throw new ApiException('微信虚拟支付实付金额不一致');
            }

            if ($acknowledged) {
                $locked->next_check_at = null;
            }
            $locked->save();
        }, 3);
    }

    private function stopChecking(WechatVirtualOrder $order): void
    {
        WechatVirtualOrder::query()->whereKey($order->id)->update(['next_check_at' => null]);
    }

    private function lock(WechatVirtualOrder $order): WechatVirtualOrder
    {
        return WechatVirtualOrder::query()->lockForUpdate()->findOrFail($order->id);
    }

    private function entitledOrders(int $appId, int $userId, int $env): Builder
    {
        return WechatVirtualOrder::query()->where([
            'app_id' => $appId,
            'user_id' => $userId,
            'env' => $env,
            'status' => WechatVirtualOrder::PAID,
        ])->whereNotNull('entitlement');
    }

    private function assertPending(WechatVirtualOrder $order): void
    {
        if ($order->status !== WechatVirtualOrder::PENDING) {
            throw new ApiException('订单已支付或已关闭');
        }
    }

    private function checkRequestProduct(WechatVirtualOrder $order, int $productId): WechatVirtualOrder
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
