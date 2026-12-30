<?php

namespace App\Support\Services;

use Yansongda\Pay\Pay;
use App\Models\AppPayment;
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

    private static function tidyWechatConfig($paymentInfo, $orderNo = ''): array
    {
        return [
            'business_app_id' => $paymentInfo['app_id'],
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
     * 微信通知按回调地址中的配置 ID 验签，停用通道后仍需处理历史订单。
     *
     * @throws ApiException
     */
    public static function getWechatConfigByPaymentId($paymentId): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('pay_channel', 'wechat')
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
            'business_app_id' => $paymentInfo['app_id'],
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

    /** 支付宝通知沿用原配置 ID，避免应用合并后按主应用误选其他商户。 */
    public static function getAlipayConfigByPaymentId($paymentId): array
    {
        $paymentInfo = AppPayment::query()->with('payment')
            ->where('pay_channel', 'alipay')
            ->where('id', $paymentId)
            ->first();

        if (empty($paymentInfo)) {
            throw new AdminException('支付宝配置信息获取失败');
        }

        return self::tidyAlipayConfig($paymentInfo);
    }

    /**
     * 固定回调按通知里的支付宝 AppID 取证书。同一 AppID 可挂多个业务应用。
     * 这里只用于验签。入账时还要按订单所属业务应用取配置，不能直接用这条记录的 business_app_id。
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

    /** 将回调所用的商户配置放入对应支付 SDK 的默认配置。 */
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
     * 直接使用下单时选中的支付宝通道，确保签名商户与订单记录一致。
     *
     * @throws ApiException
     */
    public static function getAlipayClient(AppPayment $channel, string $orderNo): \Yansongda\Pay\Provider\Alipay
    {
        $config = config('pay');
        $config['alipay']['default'] = self::tidyAlipayConfig($channel, $orderNo);

        return Pay::alipay($config);
    }

    /**
     * 用选定的微信通道和关联商户初始化 SDK，不再按支付类型重复查询。
     *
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
}
