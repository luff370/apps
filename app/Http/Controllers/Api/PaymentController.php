<?php

namespace App\Http\Controllers\Api;

use App\Models\AppPayment;
use App\Models\MemberOrder;
use App\Services\App\AppPayContactService;
use Illuminate\Http\Request;
use App\Exceptions\ApiException;
use App\Support\Services\Payment;
use App\Support\Services\WechatMiniSession;
use App\Services\Order\AlipayAgreementService;
use App\Services\Order\PaymentService;
use App\Services\Order\WechatVirtualOrderService;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use Yansongda\Artful\Exception\InvalidResponseException;
use Yansongda\Pay\Provider\Wechat;
use Yansongda\Supports\Collection;

class PaymentController extends Controller
{
    /**
     * 应用支付方式列表
     */
    public function paymentList(): \Illuminate\Http\JsonResponse
    {
        $list = AppPayment::query()
            ->where("app_id", $this->getAppId())
            ->orderBy('sort', 'desc')
            ->get();

        return $this->success($list);
    }

    /**
     * 获取当前应用下已开启的支付通道列表
     *
     * 返回每个“通道 + 支付类型”组合的一条记录（避免重复）
     */
    public function availableChannels(): \Illuminate\Http\JsonResponse
    {
        $appId = $this->getAppId();

        $payments = AppPayment::query()
            ->where('app_id', $appId)
            ->where('status', true)
            ->orderBy('sort', 'desc')
            ->orderBy('id', 'desc')
            ->get([
                'id',
                'pay_channel',
                'pay_type',
                'pay_app_id',
                'mini_original_id',
                'mch_id',
                'support_version',
            ]);

        $channelsMap = AppPayment::payChannelMap();
        $typesMap = AppPayment::payTypeMap();
        $clientVersion = $this->getAppVersion();

        $seen = [];
        $list = [];
        foreach ($payments as $payment) {
            $key = $payment->pay_channel . '_' . $payment->pay_type;
            if (!AppPayment::visibleForVersion($payment->support_version, $clientVersion)) {
                continue;
            }
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $item = [
                'pay_channel' => $payment->pay_channel,
                'pay_channel_name' => $channelsMap[$payment->pay_channel] ?? '',
                'pay_type' => $payment->pay_type,
                'pay_type_name' => $typesMap[$payment->pay_type] ?? '',
                // 支付配置所需的关键字段（前端/下单接口可按需使用）
                'pay_app_id' => $payment->pay_app_id,
            ];
            if ($payment->pay_type === AppPayment::PayTypeMini) {
                $item['mini_original_id'] = (string) $payment->mini_original_id;
            }
            if (in_array($payment->pay_type, [AppPayment::PayTypeMini, AppPayment::PayTypeMiniVirtual], true)) {
                $item['mini_path'] = AppPayment::MiniPayPath;
            }
            $list[] = $item;
        }

        return $this->success($list);
    }

    /**
     * @throws ApiException
     */
    public function orderPay(Request $request)
    {
        $orderNo = $request->get('order_no');
        $orderType = $request->get('order_type');
        $payChannel = $request->get('pay_channel');
        $payType = $request->get('pay_type');
        $supportedPayTypes = [
            Payment::PAY_TYPE_APP,
            Payment::PAY_TYPE_H5,
            Payment::PAY_TYPE_MINI,
            Payment::PAY_TYPE_CONTACT
        ];

        if (!in_array($payType, $supportedPayTypes, true)) {
            return $this->fail('未开通的支付类型：' . $payType);
        }

        switch ($orderType) {
            case "member": // 会员订单
                $order = MemberOrder::query()->where('order_no', $orderNo)->first();
                if (!$order) {
                    throw new ApiException("订单不存在,请确认订单号是否正确");
                }
                if ($order->pay_source === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
                    throw new ApiException('请使用小程序虚拟支付');
                }

                if ($order['pay_status'] == MemberOrder::PAY_STATUS_PAID) {
                    throw new ApiException('订单已支付，请勿重复支付');
                }

                if ($order['member_price'] < 0.01) {
                    throw new ApiException("订单金额不能小于0.01元");
                }

                $order->pay_type = $payChannel;
                $order->pay_source = $payType;
                $order->save();

                // $redirect_url = url('/payment/return') . "?order_id={$order_id}&type=wechat";

                switch ($payChannel) {
                    case Payment::PAY_CHANNEL_ALIPAY: // 支付宝支付
                        $payParams = [
                            'out_trade_no' => $orderNo,
                            'subject' => '会员订购',
                            'total_amount' => $order['member_price'],
                        ];
                        $agreementService = app(AlipayAgreementService::class);
                        // 自动续费目前只接了支付宝 App 支付并签约，H5 仍只能买非订阅商品。
                        if ($agreementService->isSubscribeOrder($order) && $payType !== Payment::PAY_TYPE_APP) {
                            throw new ApiException('自动续费请使用支付宝 App 支付');
                        }
                        $payClient = Payment::getAlipayClientByType($order['app_id'], $payType, $orderNo);
                        switch ($payType) {
                            case Payment::PAY_TYPE_APP:
                                // 订阅订单走支付并签约；普通订单继续走原来的 App 支付。
                                $payString = $agreementService->isSubscribeOrder($order)
                                    ? $agreementService->appPay($order)
                                    : $payClient->app($payParams)->getBody()->getContents();

                                return $this->success([
                                    'pay_string' => $payString,
                                    'pay_channel' => Payment::PAY_CHANNEL_ALIPAY,
                                    'pay_type' => Payment::PAY_TYPE_APP,
                                ]);
                            case Payment::PAY_TYPE_H5:
                                $body = $payClient->h5($payParams)->getBody()->getContents();

                                return $this->success([
                                    'pay_url' => base64_encode($body),
                                ]);
                            // return view('payment.alipay', compact('body'));
                            case Payment::PAY_TYPE_MINI:
                                return $payClient->mini($payParams);
                        }

                        return $this->fail('未开通的支付宝支付类型：' . $payType);
                        break;
                    case Payment::PAY_CHANNEL_WX:
                        if ($payType === Payment::PAY_TYPE_CONTACT) {
                            return $this->payByWechatContact($order);
                        }

                        $payParams = [
                            'out_trade_no' => $orderNo,
                            'description' => '会员订购',
                            'amount' => [
                                'total' => (int) round((float) $order['member_price'] * 100),
                                'currency' => 'CNY',
                            ],
                        ];
                        switch ($payType) {
                            case Payment::PAY_TYPE_APP:
                                $payClient = Payment::getWechatClientByType($order['app_id'], $payType, $orderNo);

                                return $this->callWechatPay($payClient, 'app', $payParams);
                            case Payment::PAY_TYPE_H5:
                                $payClient = Payment::getWechatClientByType($order['app_id'], $payType, $orderNo);
                                $payDomain = rtrim(
                                    Payment::getPayUrl(Payment::PAY_CHANNEL_WX, $payType, $order['app_id'])
                                        ?: config('app.url'),
                                    '/'
                                );
                                $payParams['scene_info'] = [
                                    'payer_client_ip' => request()->ip(),
                                    'h5_info' => [
                                        'type' => 'Wap',
                                        // 'app_url' => $payDomain,
                                    ],
                                ];

                                $h5Result = $this->callWechatPay($payClient, 'h5', $payParams);
                                $redirectUrl = $payDomain . '/api/payment/return?order_no=' . $orderNo;
                                $h5Url = $h5Result->h5_url . '&redirect_url=' . rawurlencode($redirectUrl);
                                $payUrl = $h5Url;
                                if ($this->getPlatform() != 'h5') {
                                    $payUrl = $payDomain . '/pages/pay_detail/redirect.html?pay_url=' . rawurlencode(base64_encode($h5Url));
                                }

                                return $this->success([
                                    'pay_url' => $payUrl,
                                    'h5_url' => $h5Url,
                                    'pay_domain' => $payDomain,
                                ]);
                            case Payment::PAY_TYPE_MINI:
                                return $this->payByWechatMini($order, (string) $request->get('code', ''));
                        }

                        return $this->fail('未开通的微信支付类型：' . $payType);
                        break;

                    default:
                        return $this->fail('未开通的支付渠道：' . $payChannel);
                }

                break;
        }

        return $this->fail("错误的订单类型参数");
    }

    public function payReturn(Request $request)
    {
        $orderNo = $request->get('order_no');
        $payStatus = "unpaid";
        $productName = "会员订购";
        $amount = 0;
        $payType = '';

        $order = MemberOrder::Query()->where('order_no', $orderNo)->first();
        if (!empty($order)) {
            $payStatus = $order->pay_status;
            $amount = $order['member_price'];
            $payType = $order['pay_type'];
        }

        return view('payment.return', compact('orderNo', 'payStatus', 'productName', 'amount', 'payType'));
    }

    public function orderStatus(Request $request)
    {
        $orderNo = $request->get('order_no');
        // $orderType = $request->get('order_type');

        $order = MemberOrder::Query()->select(['pay_status'])->where('order_no', $orderNo)->first();
        if (!$order) {
            return $this->fail('订单不存在');
        }

        return $this->success(['pay_status' => $order['pay_status']]);
    }

    public function test(Request $request, PaymentService $paymentService)
    {
        $orderNo = $request->get('order_no', '202410222232098467');
        $orderType = $request->get('order_type', 'member');
        $payChannel = $request->get('pay_channel', 'alipay');
        $payType = $request->get('pay_type', 'h5');
        $body = $paymentService->orderPay($orderNo, $orderType, $payChannel, $payType);

        return view('payment.h5', compact('body'));
    }

    public function miniUrlLink(Request $request, WechatVirtualOrderService $virtualOrders)
    {
        $orderNo = $request->input('order_no');
        if (!is_string($orderNo) || trim($orderNo) === '') {
            Log::warning('微信小程序链接缺少订单号', ['app_id' => $this->getAppId()]);
            return $this->fail('请提供订单号');
        }
        $envVersion = $request->input('env_version', 'release');
        if (!in_array($envVersion, ['release', 'trial', 'develop'], true)) {
            return $this->fail('env_version 仅支持 release、trial 或 develop');
        }
        $orderNo = trim($orderNo);

        $order = MemberOrder::query()
            ->where('order_no', $orderNo)
            ->where('app_id', $this->getAppId())
            ->where('user_id', authUserId())
            ->first();
        if (!$order) {
            Log::warning('微信小程序链接订单不存在', [
                'order_no' => $orderNo,
                'app_id' => $this->getAppId(),
                'user_id' => authUserId(),
            ]);
            return $this->fail('订单不存在');
        }
        if ($order->pay_status == MemberOrder::PAY_STATUS_PAID) {
            Log::info('微信小程序链接订单已支付', [
                'order_no' => $orderNo,
                'app_id' => $order->app_id,
            ]);
            return $this->fail('订单已支付，请勿重复支付');
        }

        if ($order->pay_source === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
            $link = $virtualOrders->urlLink($order, $envVersion);
        } else {
            $channel = $this->miniPaymentChannel($order);
            $link = WechatMiniSession::urlLink((string) $channel->pay_app_id, (string) $channel->app_secret, $order->order_no, $envVersion);
        }

        return $this->success(['url_link' => $link, 'env_version' => $envVersion]);
    }

    private function miniPaymentChannel(MemberOrder $order): AppPayment
    {
        $paymentInfo = AppPayment::query()
            ->with('payment')
            ->where('pay_channel', Payment::PAY_CHANNEL_WX)
            ->where('pay_type', Payment::PAY_TYPE_MINI)
            ->where('app_id', $order->app_id)
            ->where('status', true)
            ->orderByDesc('sort')
            ->orderByDesc('id')
            ->first();
        if (empty($paymentInfo) || empty($paymentInfo->payment)) {
            Log::warning('微信小程序支付未找到通道', [
                'order_no' => $order->order_no,
                'app_id' => $order->app_id,
            ]);
            throw new ApiException('微信配置信息获取失败');
        }

        return $paymentInfo;
    }

    /**
     * 小程序内预下单。App 拉起小程序后，由小程序拿 wx.login 的 code 调用。
     *
     * @throws ApiException
     */
    public function miniPrepay(Request $request)
    {
        $orderNo = trim((string) $request->get('order_no', ''));
        $code = (string) $request->get('code', '');
        Log::info('微信小程序支付请求', [
            'order_no' => $orderNo,
            'code_len' => strlen(trim($code)),
            'ip' => $request->ip(),
        ]);

        $order = MemberOrder::query()->where('order_no', $orderNo)->first();
        if (!$order) {
            Log::warning('微信小程序支付订单不存在', ['order_no' => $orderNo]);
            throw new ApiException('订单不存在,请确认订单号是否正确');
        }
        if ($order['pay_status'] == MemberOrder::PAY_STATUS_PAID) {
            Log::info('微信小程序支付订单已支付', ['order_no' => $orderNo]);
            throw new ApiException('订单已支付，请勿重复支付');
        }
        if ($order['member_price'] < 0.01) {
            Log::warning('微信小程序支付金额异常', [
                'order_no' => $orderNo,
                'amount' => $order['member_price'],
            ]);
            throw new ApiException('订单金额不能小于0.01元');
        }

        return $this->payByWechatMini($order, $code);
    }

    /**
     * @throws ApiException
     */
    private function payByWechatMini(MemberOrder $order, string $code)
    {
        if ($order->pay_source === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
            throw new ApiException('请使用小程序虚拟支付');
        }

        $paymentInfo = $this->miniPaymentChannel($order);
        $miniAppId = trim((string) $paymentInfo->pay_app_id);
        $secret = trim((string) $paymentInfo->app_secret);
        $certRelative = (string) ($paymentInfo->payment->mch_public_cert ?? '');
        $certPath = storage_path() . $certRelative;
        Log::info('微信小程序支付使用通道', [
            'order_no' => $order->order_no,
            'app_id' => $order->app_id,
            'payment_id' => $paymentInfo->id,
            'mch_id' => $paymentInfo->mch_id,
            'mini_app_id' => $miniAppId,
            'has_secret' => $secret !== '',
            'has_api_key' => trim((string) ($paymentInfo->payment->api_key ?? '')) !== '',
            'has_private_key' => trim((string) ($paymentInfo->payment->private_key ?? '')) !== '',
            'cert' => $certRelative,
            'cert_exists' => $certRelative !== '' && is_file($certPath),
        ]);
        if ($miniAppId === '' || $secret === '') {
            Log::warning('微信小程序支付缺少 AppID 或 AppSecret', [
                'order_no' => $order->order_no,
                'payment_id' => $paymentInfo->id,
            ]);
            throw new ApiException('小程序支付未配置 AppID 或 AppSecret');
        }
        if (trim((string) ($paymentInfo->payment->api_key ?? '')) === '' || trim((string) ($paymentInfo->payment->private_key ?? '')) === '') {
            Log::warning('微信小程序支付商户密钥不完整', [
                'order_no' => $order->order_no,
                'mch_id' => $paymentInfo->mch_id,
            ]);
            throw new ApiException('微信商户密钥未配置');
        }
        if ($certRelative === '' || !is_file($certPath)) {
            Log::warning('微信小程序支付商户证书不存在', [
                'order_no' => $order->order_no,
                'mch_id' => $paymentInfo->mch_id,
                'cert' => $certRelative,
                'cert_path' => $certPath,
            ]);
            throw new ApiException('微信商户证书未配置');
        }

        try {
            $openid = WechatMiniSession::openid($miniAppId, $secret, $code);
        } catch (ApiException $e) {
            Log::warning('微信小程序支付换openid失败', [
                'order_no' => $order->order_no,
                'mini_app_id' => $miniAppId,
                'message' => $e->getMessage(),
            ]);
            throw $e;
        }
        Log::info('微信小程序支付已换到openid', [
            'order_no' => $order->order_no,
            'openid' => $this->maskOpenid($openid),
        ]);

        $order->pay_type = Payment::PAY_CHANNEL_WX;
        $order->pay_source = Payment::PAY_TYPE_MINI;
        $order->save();

        $payParams = [
            'out_trade_no' => $order->order_no,
            'description' => '会员订购',
            'amount' => [
                'total' => (int) round((float) $order->member_price * 100),
                'currency' => 'CNY',
            ],
            'payer' => [
                'openid' => $openid,
            ],
        ];
        $payClient = Payment::getWechatClient($paymentInfo, $order->order_no);

        try {
            $invoke = $payClient->mini($payParams);
        } catch (InvalidResponseException $e) {
            if (!$this->isWechatReentryParameterMismatch($e)) {
                Log::error('微信小程序支付下单失败', $this->buildWechatPayErrorContext('mini', $payParams, $e));

                throw new ApiException($this->formatWechatPayErrorMessage($e));
            }

            Log::warning('微信小程序支付参数与首次不一致，关闭后重试', [
                'order_no' => $order->order_no,
                'wechat' => $this->extractWechatErrorBody($e),
            ]);
            $this->closeWechatOrder($payClient, $order->order_no, Payment::PAY_TYPE_MINI);
            $invoke = $this->callWechatPay($payClient, 'mini', $payParams);
        }

        $invokeParams = $invoke instanceof Collection ? $invoke->all() : (array) $invoke;
        $missing = [];
        foreach (['timeStamp', 'nonceStr', 'package', 'paySign'] as $field) {
            if (($invokeParams[$field] ?? '') === '') {
                $missing[] = $field;
            }
        }
        if ($missing !== []) {
            Log::error('微信小程序支付返回缺少调起参数', [
                'order_no' => $order->order_no,
                'missing' => $missing,
            ]);
            throw new ApiException('微信支付下单失败，请稍后重试');
        }
        Log::info('微信小程序支付预下单成功', [
            'order_no' => $order->order_no,
            'package' => $invokeParams['package'],
        ]);

        return $this->success([
            'order_no' => $order->order_no,
            'amount' => $order->member_price,
            'pay_channel' => Payment::PAY_CHANNEL_WX,
            'pay_type' => Payment::PAY_TYPE_MINI,
            'appId' => (string) ($invokeParams['appId'] ?? $miniAppId),
            'timeStamp' => (string) $invokeParams['timeStamp'],
            'nonceStr' => (string) $invokeParams['nonceStr'],
            'package' => (string) $invokeParams['package'],
            'signType' => (string) ($invokeParams['signType'] ?? 'RSA'),
            'paySign' => (string) $invokeParams['paySign'],
        ]);
    }

    /**
     * @throws ApiException
     */
    private function payByWechatContact(MemberOrder $order)
    {
        $contact = app(AppPayContactService::class)->pickNext((int) $order->app_id);
        if (!$contact) {
            return $this->fail('暂无可用的微信联系人');
        }

        return $this->success([
            'pay_channel' => Payment::PAY_CHANNEL_WX,
            'pay_channel_name' => '微信支付',
            'pay_type' => Payment::PAY_TYPE_CONTACT,
            'pay_type_name' => '联系人',
            'order_no' => $order->order_no,
            'amount' => $order->member_price,
            'image' => $contact->image,
            'name' => $contact->name,
        ]);
    }

    /**
     * @throws ApiException
     */
    private function callWechatPay(Wechat $payClient, string $method, array $payParams): mixed
    {
        try {
            return $payClient->{$method}($payParams);
        } catch (InvalidResponseException $e) {
            Log::error('微信支付下单失败', $this->buildWechatPayErrorContext($method, $payParams, $e));

            throw new ApiException($this->formatWechatPayErrorMessage($e));
        }
    }

    private function closeWechatOrder(Wechat $payClient, string $outTradeNo, string $payType): void
    {
        if ($outTradeNo === '') {
            return;
        }

        try {
            $payClient->close([
                'out_trade_no' => $outTradeNo,
                '_action' => $payType,
            ]);
        } catch (\Throwable $e) {
            Log::debug('关闭微信未支付订单（可忽略）', [
                'out_trade_no' => $outTradeNo,
                'pay_type' => $payType,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function isWechatReentryParameterMismatch(InvalidResponseException $e): bool
    {
        $body = $this->extractWechatErrorBody($e);

        return ($body['code'] ?? '') === 'INVALID_REQUEST'
            && str_contains((string) ($body['message'] ?? ''), '参数与首次请求时不一致');
    }

    private function extractWechatErrorBody(InvalidResponseException $e): array
    {
        $response = $e->response;

        if ($response instanceof ResponseInterface) {
            $decoded = json_decode((string) $response->getBody(), true);

            return is_array($decoded) ? $decoded : [];
        }

        if ($response instanceof Collection) {
            return $response->all();
        }

        return is_array($response) ? $response : [];
    }

    private function buildWechatPayErrorContext(string $method, array $payParams, InvalidResponseException $e): array
    {
        $context = [
            'method' => $method,
            'order_no' => $payParams['out_trade_no'] ?? null,
            'amount_total' => $payParams['amount']['total'] ?? null,
            'payer_client_ip' => $payParams['scene_info']['payer_client_ip'] ?? null,
            'exception' => $e->getMessage(),
        ];

        $response = $e->response;
        if ($response instanceof ResponseInterface) {
            $context['http_status'] = $response->getStatusCode();
            $context['wechat_body'] = (string) $response->getBody();
        } elseif ($response instanceof Collection) {
            $context['wechat_body'] = $response->all();
        } elseif (null !== $response) {
            $context['wechat_body'] = $response;
        }

        if (config('app.debug')) {
            $context['pay_params'] = $payParams;
        }

        return $context;
    }

    private function maskOpenid(string $openid): string
    {
        $openid = trim($openid);
        if (strlen($openid) <= 8) {
            return '***';
        }

        return substr($openid, 0, 4) . '***' . substr($openid, -4);
    }

    private function formatWechatPayErrorMessage(InvalidResponseException $e): string
    {
        if (!config('app.debug')) {
            return '微信支付失败，请稍后重试';
        }

        $response = $e->response;
        if ($response instanceof ResponseInterface) {
            $body = (string) $response->getBody();
            if ($body !== '') {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    $code = $decoded['code'] ?? '';
                    $detail = $decoded['message'] ?? $decoded['detail'] ?? $body;

                    return "微信支付失败 [HTTP {$response->getStatusCode()}] {$code}: {$detail}";
                }

                return "微信支付失败 [HTTP {$response->getStatusCode()}]: {$body}";
            }
        }

        return '微信支付失败: ' . $e->getMessage();
    }

}
