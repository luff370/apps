<?php

namespace App\Services\Order;

use App\Services\Service;
use App\Models\MemberOrder;
use App\Models\MemberProduct;
use App\Dao\Order\MemberOrderDao;
use App\Models\SystemPayment;
use App\Models\User;
use App\Models\SystemApp;
use App\Exceptions\RequestException;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MemberOrderService extends Service
{
    public function __construct(MemberOrderDao $memberOrderDao)
    {
        $this->dao = $memberOrderDao;
    }

    /**
     * 订单创建
     *
     * @throws RequestException
     */
    public function createOrder($userId, $productId): string
    {
        $productInfo = MemberProduct::query()
            ->where('id', $productId)
            ->where('app_id', $this->getAppId())
            ->where('is_enable', 1)
            ->first();
        $rawId = (int) \App\Support\Services\ClientRequestContext::rawAppId();
        $platform = \App\Support\Services\AppIdentity::platform($rawId);
        if ($platform && !MemberProduct::visibleProducts($this->getAppId(), $this->getPlatform(), $this->getMarketChannel())
            ->contains('id', $productId)) {
            throw new RequestException('商品不适用于当前平台');
        }
        if (empty($productInfo)) {
            throw new RequestException('产品不存在或已下架');
        }

        $orderNo = generateOrderNo($userId);
        if (MemberOrder::query()->where('order_no', $orderNo)->exists()) {
            logger()->error("重复下单-订单号已存在", ['user_id' => $userId, 'product_id' => $productId]);
            return $orderNo;
        }

        $order = $this->orderAttributes($productInfo, $userId, $orderNo);
        if ($platform) {
            $order['source_app_id'] = $rawId;
            $order['platform'] = $platform;
        }
        MemberOrder::query()->create($order);
        logger()->info("会员订单创建成功", $order);

        return $orderNo;
    }

    public function orderAttributes(MemberProduct $productInfo, int $userId, string $orderNo): array
    {
        $order = [
            'app_id' => $productInfo->app_id,
            'user_id' => $userId,
            'type' => $productInfo['is_subscribe'] == 1 ? MemberOrder::TYPE_SUBSCRIBE : MemberOrder::TYPE_SINGLE_PURCHASE, // 购买类别
            'order_no' => $orderNo,
            'member_type' => $productInfo['validity_type'],
            'quantity' => $productInfo['validity'],
            'product_id' => $productInfo->id,
            'product_name' => $productInfo['name'],
            'product_price' => $productInfo['price'],
            'member_price' => $productInfo['price'],
            'market_channel' => $this->getMarketChannel(),
            'version' => $this->getAppVersion(),
        ] + $this->orderClientLocation();

        if ($order['type'] == MemberOrder::TYPE_SINGLE_PURCHASE) {
            // 永久会员
            if ($order['member_type'] == 'year' && $order['quantity'] == 100) {
                $order['is_permanent'] = 1;
            }
        }

        return $order;
    }

    /**
     * 记下下单请求的客户端 IP 和解析出的区域。查不到区域时仍保留 IP。
     */
    private function orderClientLocation(): array
    {
        $ip = trim((string) $this->getClientIp());
        if ($ip === '') {
            return ['ip' => '', 'region' => ''];
        }

        try {
            $region = trim((string) ip2region($ip));
        } catch (\Throwable $e) {
            $region = '';
        }

        return ['ip' => $ip, 'region' => $region];
    }

    public function tidyListData($list)
    {
        // 在响应数组中格式化时间，避免模型把日期字符串转回整数。
        if ($list instanceof Collection) {
            $list = $list->toArray();
        }

        $typeMap = MemberOrder::typeMap();
        $payTypeMap = MemberOrder::payTypeMap();
        $memberTypeMap = MemberOrder::memberTypeMap();
        $memberStatusMap = MemberOrder::memberStatusMap();
        $memberStatusColorMap = MemberOrder::memberStatusColorMap();
        $payStatusMap = MemberOrder::payStatusMap();
        $payStatusColorMap = MemberOrder::payStatusColorMap();
        $refundStatusMap = MemberOrder::refundStatusMap();
        $refundStatusColorMap = MemberOrder::refundStatusColorMap();
        $purchaseProgress = $this->purchaseProgress($list);
        $payments = $this->paymentsByMchId($list);
        foreach ($list as &$item) {
            $item['type_name'] = $typeMap[$item['type']] ?? '';
            $item['member_type_name'] = $memberTypeMap[$item['member_type']] ?? '';
            $item['member_status_name'] = $memberStatusMap[$item['member_status']] ?? '';
            $item['member_status_color'] = $memberStatusColorMap[$item['member_status']] ?? '';
            $item['pay_status_name'] = $payStatusMap[$item['pay_status']] ?? '';
            $item['pay_status_color'] = $payStatusColorMap[$item['pay_status']] ?? '';
            $item['pay_type_name'] = $payTypeMap[$item['pay_type']] ?? '';
            $item['market_channel'] = SystemApp::marketChannelDisplayName($item['market_channel'] ?? '');
            $item['refund_status_name'] = $refundStatusMap[(int)($item['refund_status'] ?? 0)] ?? '';
            $item['refund_status_color'] = $refundStatusColorMap[(int)($item['refund_status'] ?? 0)] ?? '';
            if ((int)($item['refund_status'] ?? 0) !== MemberOrder::REFUND_STATUS_NONE) {
                $item['pay_status_name'] = $item['refund_status_name'];
                $item['pay_status_color'] = $item['refund_status_color'];
            }
            $item['pay_time'] = empty($item['pay_time']) ? '' : date('Y-m-d H:i', $item['pay_time']);
            $item['refund_time'] = empty($item['refund_time']) ? '' : date('Y-m-d H:i', $item['refund_time']);
            $item['product'] = [
                'id' => $item['product_id'],
                'name' => $item['product_name'],
                'price' => $item['product_price'],
            ];
            $progress = $purchaseProgress[(int) ($item['id'] ?? 0)] ?? null;
            $item['purchase_seq'] = $progress['seq'] ?? 0;
            $item['purchase_amount'] = $progress ? number_format($progress['amount'], 2, '.', '') : '';
            $item['is_repurchase'] = $progress['is_repurchase'] ?? 0;
            $mchId = trim((string)($item['mch_id'] ?? ''));
            if ($mchId === '0' || ($item['pay_status'] ?? '') !== MemberOrder::PAY_STATUS_PAID) {
                $mchId = '';
            }
            $payment = $mchId === '' ? null : ($payments[$mchId] ?? null);
            $subject = trim((string)($payment->merchant->name ?? ''));
            if ($subject === '' && $payment) {
                $subject = trim((string)$payment->name);
            }
            $item['pay_merchant_subject'] = $subject;
            $item['pay_merchant_no'] = $mchId;
        }

        return $list;
    }

    /**
     * 按订单商户号取出收款配置，并带上所属企业主体。
     */
    private function paymentsByMchId(array $list)
    {
        $mchIds = array_values(array_unique(array_filter(array_map(
            fn ($item) => ($item['pay_status'] ?? '') === MemberOrder::PAY_STATUS_PAID
                && (string)($item['mch_id'] ?? '') !== '0'
                ? (string)($item['mch_id'] ?? '')
                : '',
            $list
        ))));
        if ($mchIds === []) {
            return collect();
        }

        return SystemPayment::query()
            ->with('merchant:id,name')
            ->whereIn('mch_id', $mchIds)
            ->get()
            ->keyBy(fn (SystemPayment $payment) => (string)$payment->mch_id);
    }

    /**
     * 会员订单后台手动退款，仅记录退款结果，不调用支付渠道退款接口。
     *
     * @throws RequestException
     */
    public function refund(int $id, array $data): void
    {
        $refundPrice = $this->money($data['refund_price'] ?? 0);
        if ($refundPrice <= 0) {
            throw new RequestException('请输入退款金额');
        }

        DB::transaction(function () use ($id, $refundPrice, $data) {
            $order = MemberOrder::query()->where('id', $id)->lockForUpdate()->first();
            if (!$order) {
                throw new RequestException('订单不存在');
            }

            if (!$order->paid && $order->pay_status !== MemberOrder::PAY_STATUS_PAID) {
                throw new RequestException('未支付订单不能退款');
            }

            if ($order->member_status !== MemberOrder::MEMBER_STATUS_ACTIVE && (int)$order->refund_status === MemberOrder::REFUND_STATUS_NONE) {
                throw new RequestException('只有有效状态的会员订单可以退款');
            }

            if ((int)$order->refund_status === MemberOrder::REFUND_STATUS_REFUNDED) {
                throw new RequestException('订单已退款');
            }

            $payPrice = $this->money($order->pay_price);
            $refundedPrice = $this->money($order->refund_price);
            $totalRefundPrice = $this->money($refundedPrice + $refundPrice);
            if ($totalRefundPrice > $payPrice) {
                throw new RequestException('退款金额不能大于订单金额');
            }

            $fullyRefunded = $totalRefundPrice >= $payPrice;
            $order->refund_status = $fullyRefunded ? MemberOrder::REFUND_STATUS_REFUNDED : MemberOrder::REFUND_STATUS_PARTIAL;
            $order->refund_price = $totalRefundPrice;
            $order->refund_time = time();
            if (trim((string)($data['remark'] ?? '')) !== '') {
                $order->remark = trim((string)$data['remark']);
            }

            // 部分退款只记金额。整单退完才扣掉这一单的会员时长，仍未过期则保持会员有效。
            if ($fullyRefunded) {
                $user = User::query()->where('id', $order->user_id)->lockForUpdate()->first();
                if ($user) {
                    $this->rewindMemberExpiry($user, $order);
                    $user->save();
                }
            }

            $order->save();
        });
    }

    /**
     * 从当前到期时间扣掉本单时长。扣完仍未到期则不改会员状态。
     */
    private function rewindMemberExpiry(User $user, MemberOrder $order): void
    {
        $base = (int) $user->overdue_time;
        if ($base <= 0) {
            $base = time();
        }

        $overdueTime = Carbon::createFromTimestamp($base);
        $quantity = (int) $order->quantity;
        switch ($order->member_type) {
            case 'year':
                $overdueTime->subYears($quantity);
                break;
            case 'quarter':
                $overdueTime->subMonths($quantity * 3);
                break;
            case 'month':
                $overdueTime->subMonths($quantity);
                break;
            case 'week':
                $overdueTime->subWeeks($quantity);
                break;
            case 'day':
                $overdueTime->subDays($quantity);
                break;
            default:
                if ((int) $order->vip_day > 0) {
                    $overdueTime->subDays((int) $order->vip_day);
                }
                break;
        }

        $user->overdue_time = $overdueTime->unix();
        $user->expires_date = $overdueTime->toDateTimeString();
        if ($user->overdue_time < time()) {
            $user->is_vip = 0;
            $order->member_status = MemberOrder::MEMBER_STATUS_EXPIRED;
        }
    }

    /**
     * @throws RequestException
     */
    public function remark(int $id, string $remark): void
    {
        if ($id <= 0) {
            throw new RequestException('订单不存在');
        }

        $this->dao->update($id, ['remark' => trim($remark)]);
    }

    /**
     * 按支付时间排出每个用户仍有效的成功订单。已退款或退完后金额为 0 的不参与排序，部分退款按剩余金额累计。
     */
    private function purchaseProgress($list): array
    {
        $userIds = [];
        foreach ($list as $item) {
            $userId = (int) ($item['user_id'] ?? 0);
            if ($userId > 0) {
                $userIds[$userId] = $userId;
            }
        }
        if ($userIds === []) {
            return [];
        }

        $rows = MemberOrder::query()
            ->whereIn('user_id', array_values($userIds))
            ->where('pay_status', MemberOrder::PAY_STATUS_PAID)
            ->where('refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)
            ->orderBy('pay_time')
            ->orderBy('id')
            ->get(['id', 'user_id', 'pay_price', 'refund_price']);

        $progress = [];
        $seq = [];
        $amount = [];
        foreach ($rows as $row) {
            $net = round((float) $row->pay_price - (float) $row->refund_price, 2);
            if ($net <= 0) {
                continue;
            }
            $userId = (int) $row->user_id;
            $seq[$userId] = ($seq[$userId] ?? 0) + 1;
            $amount[$userId] = round(($amount[$userId] ?? 0) + $net, 2);
            $progress[(int) $row->id] = [
                'seq' => $seq[$userId],
                'amount' => $amount[$userId],
                'is_repurchase' => $seq[$userId] >= 2 ? 1 : 0,
            ];
        }

        return $progress;
    }

    private function money(float|int|string $value): float
    {
        return round((float)$value, 2);
    }
}
