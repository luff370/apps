<?php

namespace App\Http\Controllers\Api;

use App\Models\MemberOrder;
use App\Services\Order\WechatVirtualOrderService;
use App\Support\Services\WechatMessagePush;
use App\Support\Services\WechatVirtualPay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class WechatVirtualPayController extends Controller
{
    private const ORDER_NUMBER_RULE = 'required|string|max:32';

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
        if ($config === null) {
            Log::warning('微信虚拟支付通知配置未找到', ['mini_app_id' => $appId]);
            abort(404);
        }

        try {
            if ($request->isMethod('GET')) {
                return response($push->verifyUrl($request, $config['push_token']), 200, ['Content-Type' => 'text/plain']);
            }

            $event = $push->event($request, $appId, $config['push_token'], $config['push_aes_key']);
        } catch (AccessDeniedHttpException $exception) {
            Log::warning('微信虚拟支付通知校验失败', [
                'mini_app_id' => $appId,
                'method' => $request->method(),
                'reason' => $exception->getMessage(),
            ]);

            throw new AccessDeniedHttpException();
        }

        if ($event['Event'] === 'xpay_goods_deliver_notify') {
            try {
                $this->orders->deliverFromPush($appId, $event);
            } catch (\Throwable $exception) {
                $orderNo = $event['OutTradeNo'] ?? null;
                $originalAmount = $event['GoodsInfo']['OrigPrice'] ?? null;
                $paidAmount = $event['GoodsInfo']['ActualPrice'] ?? null;
                Log::error('微信虚拟支付通知到账失败', [
                    'mini_app_id' => $appId,
                    'order_no' => is_string($orderNo) ? $orderNo : null,
                    'original_amount_fen' => is_int($originalAmount) ? $originalAmount : null,
                    'paid_amount_fen' => is_int($paidAmount) ? $paidAmount : null,
                    'reason' => $exception->getMessage(),
                ]);

                return response()->json(['ErrCode' => 1, 'ErrMsg' => 'delivery failed']);
            }
        }

        return response('success', 200, ['Content-Type' => 'text/plain']);
    }

    private function orderData(MemberOrder $order): array
    {
        return [
            'order_no' => $order->order_no,
            'status' => $order->pay_status === MemberOrder::PAY_STATUS_UNPAID ? 'pending' : $order->pay_status,
            'product_name' => $order->product_name,
            'amount' => (int) round($order->member_price * 100),
        ];
    }
}
