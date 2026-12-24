<?php

namespace App\Support\Services;

use App\Exceptions\ApiException;
use App\Models\AppPayment;
use App\Models\MemberOrder;
use App\Models\WechatVirtualOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class WechatVirtualPay
{
    public function app(int $appId, bool $includeDisabled = false, ?string $platform = null): array
    {
        $payment = AppPayment::query()->wechatVirtual()->where('app_id', $appId)->first();
        if (!$payment) {
            throw new ApiException('当前应用未配置微信虚拟支付');
        }
        if (!$includeDisabled && (!$payment->status || !$payment->mch_id)) {
            throw new ApiException('当前应用未启用微信虚拟支付通道');
        }

        // 只有客户端下单和拉起链接时传平台。小程序预支付、回调和对账沿用原流程。
        $scope = $payment->platform ?? 'all';
        if ($platform !== null && $scope !== 'all' && $scope !== $platform) {
            throw new ApiException('当前平台未开放微信虚拟支付');
        }

        $app = $this->settings($payment);
        if (empty($app['mini_app_id']) || empty($app['mini_app_secret']) || empty($app['offer_id'])) {
            throw new ApiException('当前应用未配置微信虚拟支付');
        }
        if (!$includeDisabled && !self::hasPush($app)) {
            throw new ApiException('当前应用未配置微信虚拟支付成功通知');
        }

        return $app;
    }

    public function appForPush(string $miniAppId): ?array
    {
        $payments = AppPayment::query()->wechatVirtual()->where('pay_app_id', $miniAppId)->get();
        foreach ($payments as $payment) {
            $app = $this->settings($payment);
            if (self::hasPush($app)) {
                return $app;
            }
        }

        return null;
    }

    private static function hasPush(array $app): bool
    {
        return !empty($app['push_token']) && !empty($app['push_aes_key']);
    }

    private function settings(AppPayment $payment): array
    {
        $settings = $payment->virtual_config ?? [];

        return [
            'mini_app_id' => $payment->pay_app_id,
            'mini_app_secret' => $settings['app_secret'] ?? null,
            'env' => 0,
        ] + $settings;
    }

    public function paymentData(MemberOrder $order, WechatVirtualOrder $virtualOrder, array $app, string $sessionKey): array
    {
        $signData = json_encode([
            'attach' => $order->order_no,
            'buyQuantity' => 1,
            'currencyType' => 'CNY',
            'env' => $virtualOrder->env,
            'goodsPrice' => (int) round($order->member_price * 100),
            'offerId' => (string) $app['offer_id'],
            'outTradeNo' => $order->order_no,
            'productId' => $virtualOrder->wechat_product_id,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'mode' => 'short_series_goods',
            'signData' => $signData,
            'paySig' => $this->sign('requestVirtualPayment', $signData, $this->appKey($app, $virtualOrder->env)),
            'signature' => hash_hmac('sha256', $signData, $sessionKey),
        ];
    }

    public function appKey(array $app, int $env): string
    {
        if ($env !== 0) {
            throw new ApiException('当前环境不可使用此虚拟支付配置');
        }

        $key = $app['app_key'] ?? '';
        if ($key === '') {
            throw new ApiException('微信虚拟支付未配置 AppKey');
        }

        return $key;
    }

    public function queryOrder(MemberOrder $order, WechatVirtualOrder $virtualOrder): array
    {
        return $this->request($order->app_id, $virtualOrder->env, '/xpay/query_order', [
            'openid' => $virtualOrder->openid,
            'env' => $virtualOrder->env,
            'order_id' => $order->order_no,
        ])['order'] ?? [];
    }

    public function confirmDelivery(MemberOrder $order, WechatVirtualOrder $virtualOrder): void
    {
        $this->request($order->app_id, $virtualOrder->env, '/xpay/notify_provide_goods', [
            'env' => $virtualOrder->env,
            'order_id' => $order->order_no,
        ]);
    }

    private function request(int $appId, int $env, string $path, array $data): array
    {
        $app = $this->app($appId, includeDisabled: true);
        $key = $this->appKey($app, $env);
        $cacheKey = 'wechat_virtual_pay:access_token:' . $app['mini_app_id'];
        $token = Cache::remember($cacheKey, now()->addMinutes(5), function () use ($app) {
            return WechatMiniSession::accessToken($app['mini_app_id'], $app['mini_app_secret']);
        });
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $query = ['access_token' => $token, 'pay_sig' => $this->sign($path, $body, $key)];

        try {
            $response = Http::timeout(5)->acceptJson()->withBody($body, 'application/json')
                ->post('https://api.weixin.qq.com' . $path . '?' . http_build_query($query));
        } catch (ConnectionException $e) {
            throw new ApiException('连接微信虚拟支付失败');
        }

        $result = $response->json();
        $code = $result['errcode'] ?? null;
        if (!$response->successful() || $code !== 0) {
            if (in_array($code, [40001, 40014, 42001], true)) {
                Cache::forget($cacheKey);
            }

            throw new ApiException('微信虚拟支付接口失败 ' . $path . ' [' . (is_int($code) ? $code : $response->status()) . ']');
        }

        return $result;
    }

    private function sign(string $path, string $body, string $key): string
    {
        return hash_hmac('sha256', $path . '&' . $body, $key);
    }
}
