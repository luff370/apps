<?php

namespace App\Http\Controllers\Api;

use App\Models\WechatVirtualOrder;
use App\Services\Order\WechatVirtualOrderService;
use App\Support\Services\WechatMessagePush;
use App\Support\Services\WechatVirtualPay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class WechatVirtualPayController extends Controller
{
    private const ORDER_NUMBER_RULE = 'required|string|size:' . WechatVirtualOrder::ORDER_NUMBER_LENGTH;

    public function __construct(private WechatVirtualOrderService $orders)
    {
    }

    public function order(Request $request): JsonResponse
    {
        $input = $request->validate(['product_id' => 'required|integer|min:1', 'request_id' => 'required|uuid']);
        $order = $this->orders->create((int) $this->getAppId(), authUserId(), $input['product_id'], strtolower($input['request_id']));

        return $this->success($this->orderData($order) + ['payment_token' => $this->orders->newPaymentToken($order)]);
    }

    public function urlLink(Request $request): JsonResponse
    {
        $input = $request->validate(['order_no' => self::ORDER_NUMBER_RULE, 'env_version' => 'sometimes|in:release,trial,develop']);
        $order = $this->orders->getOwnedOrder((int) $this->getAppId(), authUserId(), $input['order_no']);

        return $this->success(['url_link' => $this->orders->urlLink($order, $input['env_version'] ?? 'release')]);
    }

    public function orderStatus(Request $request): JsonResponse
    {
        $input = $request->validate(['order_no' => self::ORDER_NUMBER_RULE]);
        $order = $this->orders->getOwnedOrder((int) $this->getAppId(), authUserId(), $input['order_no']);

        return $this->success($this->orderData($order));
    }

    public function entitlements(): JsonResponse
    {
        return $this->success(['light_packs' => $this->orders->entitlements((int) $this->getAppId(), authUserId())]);
    }

    public function prepay(Request $request): JsonResponse
    {
        $input = $request->validate(['order_no' => self::ORDER_NUMBER_RULE, 'payment_token' => 'required|string|max:100', 'code' => 'required|string|max:256']);
        $order = $this->orders->getOrderForMiniProgram($input['order_no'], $input['payment_token']);

        return $this->success($this->orders->prepay($order, $input['code']));
    }

    public function miniStatus(Request $request): JsonResponse
    {
        $input = $request->validate(['order_no' => self::ORDER_NUMBER_RULE, 'payment_token' => 'required|string|max:100']);
        $order = $this->orders->getOrderForMiniProgram($input['order_no'], $input['payment_token']);

        return $this->success($this->orderData($order));
    }

    public function notify(Request $request, string $appId, WechatVirtualPay $wechat, WechatMessagePush $push): Response
    {
        $config = $wechat->appForPush($appId);
        abort_if($config === null, 404);
        if ($request->isMethod('GET')) {
            return response($push->verifyUrl($request, $config['push_token']), 200, ['Content-Type' => 'text/plain']);
        }

        $event = $push->event($request, $appId, $config['push_token'], $config['push_aes_key']);
        if ($event['Event'] === 'xpay_goods_deliver_notify') {
            try {
                $this->orders->deliverFromPush($appId, $event);
            } catch (\Throwable $exception) {
                Log::error('微信虚拟支付发货失败', [
                    'order_no' => $event['OutTradeNo'] ?? null,
                    'error' => $exception->getMessage(),
                ]);

                return response()->json(['ErrCode' => 1, 'ErrMsg' => 'delivery failed']);
            }
        }

        return response('success', 200, ['Content-Type' => 'text/plain']);
    }

    private function orderData(WechatVirtualOrder $order): array
    {
        return [
            'order_no' => $order->order_no,
            'status' => $order->status,
            'product_name' => $order->product_name,
            'amount' => $order->amount,
            'entitlement' => $order->status === WechatVirtualOrder::PAID ? $order->entitlement : null,
        ];
    }
}
