<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Models\MemberProduct;
use App\Models\MemberOrder;
use App\Models\UserWithdrawal;
use App\Exceptions\RequestException;
use App\Services\Order\MemberOrderService;
use App\Services\Order\WechatVirtualOrderService;

class MemberController extends Controller
{
    public function info(Request $request): \Illuminate\Http\JsonResponse
    {
        $info = [
            'image' => '',
            'equity' => [
                'Chat-4大语言模型',
                '200+海量场景，持续更新！',
                '每日赠送50000字数！',
                '无广告！无广告！无广告！',
            ],
            'buy_info' => '免费试用3天，此后仅需168/年',
            'member_agreement' => '',
        ];

        return $this->success($info);
    }

    public function list(Request $request): \Illuminate\Http\JsonResponse
    {
        $list = MemberProduct::visibleProducts(
            $this->getAppId(),
            $this->getPlatform(),
            $this->getMarketChannel(),
            $this->getLanguage()
        );

        if ($this->getAppId() == 10038) {
            $productIds = $list->pluck('id')->toArray();
            $productIdsForWithdraw = UserWithdrawal::query()
                ->whereIn('product_id', $productIds)
                ->where('today_withdrawal_count_mark', 1)
                ->where('apply_time', 'between', [date('Y-m-d 00:00:00'), date('Y-m-d 23:59:59')])
                ->pluck('product_id')
                ->toArray();

            $list = $list->map(function ($item) use ($productIdsForWithdraw) {
                $item->total_withdrawal_count = 1;
                if (in_array($item->id, $productIdsForWithdraw)) {
                    $item->withdrawal_count = 1;
                }

                return $item;
            });
        }

        return $this->success($list);
    }

    /**
     * @throws RequestException
     */
    public function order(Request $request, MemberOrderService $orderService, WechatVirtualOrderService $virtualOrders): \Illuminate\Http\JsonResponse
    {
        if ($request->input('pay_type') === MemberOrder::PAY_SOURCE_WECHAT_VIRTUAL) {
            $input = $request->validate(['product_id' => 'required|integer|min:1', 'request_id' => 'sometimes|required|uuid']);
            $requestId = isset($input['request_id']) ? strtolower($input['request_id']) : null;
            $order = $virtualOrders->create((int) $this->getAppId(), authUserId(), $input['product_id'], $requestId);

            return $this->success(['order_no' => $order->order_no, 'payment_token' => $virtualOrders->newPaymentToken($order)]);
        }

        $productId = $request->get('product_id');

        $orderNo = $orderService->createOrder(authUserId(), $productId);

        return $this->success(['order_no' => $orderNo]);
    }
}
