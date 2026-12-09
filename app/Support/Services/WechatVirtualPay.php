<?php

namespace App\Support\Services;

use App\Exceptions\ApiException;
use App\Models\WechatVirtualOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class WechatVirtualPay
{
    public function app(int $appId): array
    {
        $app = config("wechat_virtual_pay.apps.{$appId}", []);
        if (empty($app['mini_app_id']) || empty($app['mini_app_secret']) || empty($app['offer_id'])) {
            throw new ApiException('当前应用未配置微信虚拟支付');
        }

        return $app;
    }

    public function appForOrder(WechatVirtualOrder $order): array
    {
        $app = $this->app($order->app_id);
        if ($app['mini_app_id'] !== $order->mini_app_id || (string) $app['offer_id'] !== $order->offer_id) {
            throw new ApiException('微信虚拟支付订单所属配置已变更');
        }

        return $app;
    }

    public function appForPush(string $miniAppId): ?array
    {
        foreach (config('wechat_virtual_pay.apps', []) as $app) {
            if (($app['mini_app_id'] ?? null) === $miniAppId && !empty($app['push_token']) && !empty($app['push_aes_key'])) {
                return $app;
            }
        }

        return null;
    }

    public function paymentData(WechatVirtualOrder $order, string $sessionKey): array
    {
        $signData = json_encode([
            'attach' => $order->order_no,
            'buyQuantity' => 1,
            'currencyType' => 'CNY',
            'env' => $order->env,
            'goodsPrice' => $order->amount,
            'offerId' => $order->offer_id,
            'outTradeNo' => $order->order_no,
            'productId' => $order->wechat_product_id,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'mode' => 'short_series_goods',
            'signData' => $signData,
            'paySig' => $this->sign('requestVirtualPayment', $signData, $this->appKey($this->appForOrder($order), $order->env)),
            'signature' => hash_hmac('sha256', $signData, $sessionKey),
        ];
    }

    public function appKey(array $app, int $env): string
    {
        if (!in_array($env, [0, 1], true) || ($env === 1 && app()->isProduction())) {
            throw new ApiException('当前环境不可使用此虚拟支付配置');
        }

        $key = $app[$env === 0 ? 'app_key' : 'sandbox_app_key'] ?? '';
        if ($key === '') {
            throw new ApiException('微信虚拟支付未配置 AppKey');
        }

        return $key;
    }

    public function queryOrder(WechatVirtualOrder $order): array
    {
        return $this->request($order, '/xpay/query_order', [
            'openid' => $order->openid,
            'env' => $order->env,
            'order_id' => $order->order_no,
        ])['order'] ?? [];
    }

    public function confirmDelivery(WechatVirtualOrder $order): void
    {
        $this->request($order, '/xpay/notify_provide_goods', [
            'env' => $order->env,
            'order_id' => $order->order_no,
        ]);
    }

    private function request(WechatVirtualOrder $order, string $path, array $data): array
    {
        $app = $this->appForOrder($order);
        $key = $this->appKey($app, $order->env);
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
