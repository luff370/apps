<?php

namespace App\Support\Services;

use Yansongda\Pay\Pay;
use App\Models\AppPayment;
use App\Models\SystemPayment;
use App\Exceptions\ApiException;
use App\Exceptions\AdminException;

class Payment
{
    const PAY_CHANNEL_WX = 'wechat';

    const PAY_CHANNEL_ALIPAY = 'alipay';

    const PAY_TYPE_APP = 'app';

    const PAY_TYPE_H5 = 'h5';

    const PAY_TYPE_MINI = 'mini';

    const PAY_TYPE_CONTACT = 'contact';

    public static function getWechatConfigs(): array
    {
        $configs = [];
        $payments = SystemPayment::query()->where('type', SystemPayment::PayTypeWechat)->where('is_enable', true)->get();
        foreach ($payments as $payment) {
            $configs[$payment['mch_id']] = [
                'mch_id' => $payment['mch_id'],
                'mch_secret_key' => $payment['api_key'],
                'mch_secret_cert' => str_replace(['-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----', "\n"], '', $payment['private_key']),
                'mch_public_cert_path' => storage_path() . $payment['mch_public_cert'],
                'mp_app_id' => '',
                'mini_app_id' => '',
            ];
        }

        $appPayments = AppPayment::query()->where('pay_type', SystemPayment::PayTypeWechat)->where('status', true)->get();
        foreach ($appPayments as $appPayment) {
            switch ($appPayment['app_type']) {
                case 'h5':
                case 'wechat':
                    $configs[$appPayment['mch_id']]['mp_app_id'] = $appPayment['pay_app_id'];
                    break;
                case 'mini':
                    $configs[$appPayment['mch_id']]['mini_app_id'] = $appPayment['pay_app_id'];
                    break;
            }
        }

        return ['wechat' => $configs];
    }

    private static function tidyWechatConfig($paymentInfo, $orderNo = ''): array
    {
        return [
            'mch_id' => $paymentInfo['mch_id'],
            'mch_secret_key' => $paymentInfo['payment']['api_key'],
            'mch_secret_cert' => str_replace(['-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----', "\n"], '', $paymentInfo['payment']['private_key']),
            'mch_public_cert_path' => storage_path() . $paymentInfo['payment']['mch_public_cert'],
            'wechat_public_cert_path' => self::wechatPublicCertPath($paymentInfo['payment']),
            'return_url' => $paymentInfo['return_url'] . "/payment/return?order_no=" . $orderNo,
            'notify_url' => $paymentInfo['notify_url'],
            'mp_app_id' => $paymentInfo['pay_type'] == AppPayment::PayTypeH5 ? $paymentInfo['pay_app_id'] : '',
            'mini_app_id' => $paymentInfo['pay_type'] == AppPayment::PayTypeMini ? $paymentInfo['pay_app_id'] : '',
            'app_id' => $paymentInfo['pay_type'] == AppPayment::PayTypeApp ? $paymentInfo['pay_app_id'] : '',
            'pay_channel' => $paymentInfo['pay_channel'],
            'pay_type' => $paymentInfo['pay_type'],
        ];
    }

    /**
     * 微信支付公钥。配置后验签不再请求已停用的平台证书接口。
     */
    private static function wechatPublicCertPath($payment): array
    {
        $keyId = trim((string) ($payment['wechat_public_key_id'] ?? ''));
        $key = trim((string) ($payment['wechat_public_key'] ?? ''));
        if ($keyId === '' || $key === '') {
            return [];
        }
        if (!str_contains($key, 'BEGIN PUBLIC KEY')) {
            $key = storage_path() . $key;
        }

        return [$keyId => $key];
    }

    /**
     * @throws ApiException
     */
    public static function getWechatConfigByType($payType, $appId, $orderNo = ''): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('pay_channel', 'wechat')
            ->where('pay_type', $payType)
            ->where('app_id', $appId)
            ->where('status', true)
            ->first();
        if (empty($paymentInfo)) {
            throw new ApiException('微信配置信息获取失败');
        }

        return self::tidyWechatConfig($paymentInfo, $orderNo);
    }

    /**
     * @throws ApiException
     */
    public static function getWechatConfigByPaymentId($paymentId): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('id', $paymentId)
            ->first();

        if (empty($paymentInfo)) {
            throw new ApiException('微信配置信息获取失败');
        }

        return self::tidyWechatConfig($paymentInfo);
    }

    private static function tidyAlipayConfig($paymentInfo, $orderNo = ''): array
    {
        return [
            'mch_id' => $paymentInfo['mch_id'],
            'app_id' => $paymentInfo['pay_app_id'],
            'app_secret_cert' => $paymentInfo['payment']['private_key'],
            'app_public_cert_path' => storage_path() . $paymentInfo['payment']['public_key'],
            'alipay_public_cert_path' => storage_path() . $paymentInfo['payment']['mch_public_cert'],
            'alipay_root_cert_path' => storage_path() . $paymentInfo['payment']['mch_root_cert'],
            'return_url' => empty($paymentInfo['return_url']) ? '' : ($paymentInfo['return_url'] . "/payment/return?order_no=" . $orderNo),
            'notify_url' => $paymentInfo['notify_url'],
            'pay_channel' => $paymentInfo['pay_channel'],
            'pay_type' => $paymentInfo['pay_type'],
        ];
    }

    /**
     * @throws ApiException
     */
    public static function getAlipayConfigByType($type, $appId, $orderNo = ''): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('pay_channel', 'alipay')
            ->where('pay_type', $type)
            ->where('app_id', $appId)
            ->where('status', true)
            ->first();

        if (empty($paymentInfo)) {
            throw new ApiException('支付宝配置信息获取失败');
        }

        return self::tidyAlipayConfig($paymentInfo, $orderNo);
    }

    public static function getAlipayConfigByPaymentId($paymentId): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('id', $paymentId)
            ->first();

        if (empty($paymentInfo)) {
            throw new AdminException('支付宝配置信息获取失败');
        }

        return self::tidyAlipayConfig($paymentInfo);
    }

    /**
     * 固定回调按通知里的支付宝 AppID 取证书。同一 AppID 可挂多个业务应用。
     *
     * @throws AdminException
     */
    public static function getAlipayConfigByAlipayAppId(string $alipayAppId): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('pay_channel', self::PAY_CHANNEL_ALIPAY)
            ->where('mch_id', $alipayAppId)
            ->where('status', true)
            ->orderByDesc('id')
            ->first();

        if (empty($paymentInfo)) {
            $paymentInfo = AppPayment::query()->with('payment')
                ->where('pay_channel', self::PAY_CHANNEL_ALIPAY)
                ->where('mch_id', $alipayAppId)
                ->orderByDesc('id')
                ->first();
        }

        if (empty($paymentInfo) || empty($paymentInfo->payment)) {
            throw new AdminException('支付宝配置信息获取失败');
        }

        return self::tidyAlipayConfig($paymentInfo);
    }

    /**
     * 支付并签约、续费扣款、应用网关共用的固定回调。
     * 地址跟 APP_URL 走，线上必须是支付宝能访问的 HTTPS 地址。
     */
    public static function alipayNotifyUrl(): string
    {
        return url('/api/payment/alipay/notify');
    }

    public static function tidyForPayConfig(string $type, array $config)
    {
        $payConfig = config("pay");
        switch ($type) {
            case "alipay":
                $payConfig['alipay']['default'] = $config;
                break;
            case "wechat":
                $payConfig['wechat']['default'] = $config;
                break;
        }

        return $payConfig;
    }

    /**
     * @throws ApiException
     */
    public static function getAlipayClientByType($appId, $type, $orderNo = ''): \Yansongda\Pay\Provider\Alipay
    {
        $payConfig = config("pay");
        $config = self::getAlipayConfigByType($type, $appId, $orderNo);
        $payConfig['alipay']['default'] = $config;

        // dd($config);

        return Pay::alipay($payConfig);
    }

    /**
     * @throws ApiException
     */
    public static function getWechatClientByType($appId, $type, $orderNo = ''): \Yansongda\Pay\Provider\Wechat
    {
        $payConfig = config("pay");
        $config = self::getWechatConfigByType($type, $appId, $orderNo);
        $payConfig['wechat']['default'] = $config;

        return Pay::wechat($payConfig);
    }

    /**
     * @throws ApiException
     */
    public static function getWechatClient(AppPayment $paymentInfo, string $orderNo = ''): \Yansongda\Pay\Provider\Wechat
    {
        if (!$paymentInfo->relationLoaded('payment')) {
            $paymentInfo->load('payment');
        }
        if (empty($paymentInfo->payment)) {
            throw new ApiException('微信配置信息获取失败');
        }

        $payConfig = config('pay');
        $payConfig['wechat']['default'] = self::tidyWechatConfig($paymentInfo, $orderNo);

        return Pay::wechat($payConfig);
    }

    public static function getPayUrl($channel, $payType, $appId)
    {
        return AppPayment::query()
            ->where('pay_channel', $channel)
            ->where('pay_type', $payType)
            ->where('app_id', $appId)
            ->value('return_url');
    }
}
