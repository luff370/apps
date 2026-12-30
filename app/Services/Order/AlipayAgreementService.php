<?php

namespace App\Services\Order;

use Carbon\Carbon;
use App\Models\AlipayAgreement;
use App\Models\AppPayment;
use App\Models\MemberOrder;
use App\Models\MemberProduct;
use App\Models\SystemPayment;
use App\Exceptions\ApiException;
use App\Support\Services\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Yansongda\Artful\Plugin\ParserPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\AddPayloadSignaturePlugin;
use Yansongda\Pay\Plugin\Alipay\V2\AddRadarPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\FormatPayloadBizContentPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\Pay\Agreement\Pay\AppPayPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\Pay\Agreement\Pay\PayPlugin as AgreementPayPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\ResponseInvokeStringPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\ResponsePlugin;
use Yansongda\Pay\Plugin\Alipay\V2\StartPlugin;
use Yansongda\Pay\Plugin\Alipay\V2\VerifySignaturePlugin;

/**
 * 支付宝商家扣款：支付并签约、签约/解约通知、到期续费扣款。
 * 普通支付宝 App 支付不走这里。
 */
class AlipayAgreementService
{
    /** 商家扣款默认场景码。后台支付通道未填写时使用。 */
    public const DEFAULT_SIGN_SCENE = 'INDUSTRY|DEFAULT_SCENE';

    public function __construct(private PaymentService $paymentService)
    {
    }

    /** 会员商品开启自动订阅后，下单会把订单 type 记为自动续费。 */
    public function isSubscribeOrder(MemberOrder $order): bool
    {
        return (int) $order->type === MemberOrder::TYPE_SUBSCRIBE;
    }

    /**
     * 生成 App 支付并签约的订单串。客户端仍按普通支付宝 App 支付拉起 pay_string。
     *
     * @throws ApiException
     */
    public function appPay(MemberOrder $order, ?AppPayment $payment = null): string
    {
        $product = $this->productFor($order);
        $rule = $this->periodRule($product);
        $renewalAmount = $this->renewalAmount($product);
        $this->assertAmounts((float) $order->member_price, $renewalAmount);

        $payment = $this->paymentChannel($order, $payment);
        $agreement = $this->pendingAgreement($order, $product, $payment, $rule, $renewalAmount);
        $notifyUrl = Payment::alipayNotifyUrl();
        $client = Payment::getAlipayClient($payment, $order->order_no);

        // 外层 product_code 必须是 App 支付的 QUICK_MSECURITY_PAY。
        // 商家扣款产品码 GENERAL_WITHHOLDING 只能放在 agreement_sign_params 里。
        // notify_url 和 sign_notify_url 都指向固定回调，避免同一支付宝 AppID 被多个业务应用共用时对不上支付配置 ID。
        $payString = $client->pay([
            StartPlugin::class,
            AppPayPlugin::class,
            FormatPayloadBizContentPlugin::class,
            AddPayloadSignaturePlugin::class,
            ResponseInvokeStringPlugin::class,
            ParserPlugin::class,
        ], [
            'out_trade_no' => $order->order_no,
            'total_amount' => $order->member_price,
            'subject' => '会员订购',
            'product_code' => 'QUICK_MSECURITY_PAY',
            '_notify_url' => $notifyUrl,
            'agreement_sign_params' => [
                'product_code' => 'GENERAL_WITHHOLDING',
                'personal_product_code' => 'CYCLE_PAY_AUTH_P',
                'sign_scene' => $agreement->sign_scene,
                'external_agreement_no' => $agreement->external_agreement_no,
                'sign_notify_url' => $notifyUrl,
                'access_params' => ['channel' => 'ALIPAYAPP'],
                'period_rule_params' => [
                    'period_type' => $rule['period_type'],
                    'period' => $rule['period'],
                    'execute_time' => $this->executeDate($rule['period_type'], $rule['period']),
                    'single_amount' => number_format($renewalAmount, 2, '.', ''),
                ],
            ],
        ])->getBody()->getContents();

        $order->is_subscribe = 1;
        $order->save();

        return $payString;
    }

    /**
     * 处理固定回调。通知是明文，调用方必须先按 app_id 选证书并验签。
     * 签约、解约看 notify_type；支付成功看 trade_status 和 out_trade_no。
     *
     * @param array<string, mixed> $payload
     */
    public function handleNotify(array $payload): void
    {
        $notifyType = (string) ($payload['notify_type'] ?? '');
        if (in_array($notifyType, ['dut_user_sign', 'dut_user_unsign'], true) || (isset($payload['agreement_no']) && !isset($payload['trade_status']))) {
            if (($payload['status'] ?? '') === 'UNSIGN' || $notifyType === 'dut_user_unsign') {
                $this->markUnsigned($payload);
                return;
            }
            $this->markSigned($payload);
            return;
        }

        $tradeStatus = (string) ($payload['trade_status'] ?? '');
        if (!in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            throw new ApiException('支付宝支付状态异常');
        }

        $orderNo = (string) ($payload['out_trade_no'] ?? '');
        $order = MemberOrder::query()->where('order_no', $orderNo)->first();
        if (!$order) {
            throw new ApiException('订单获取失败');
        }

        // 固定回调按支付宝 AppID 验签。同一 AppID 可能挂多个业务应用，入账必须用订单自己的支付配置。
        $config = $this->paymentConfigFor($order, $orderNo);
        if (($payload['app_id'] ?? '') !== '' && (string) $payload['app_id'] !== (string) $config['app_id']) {
            Log::error('支付宝通知应用不匹配', [
                'order_no' => $orderNo,
                'expected_app_id' => $config['app_id'] ?? null,
                'actual_app_id' => $payload['app_id'] ?? null,
                'business_app_id' => $config['business_app_id'] ?? null,
            ]);
        }

        $this->paymentService->paySuccessful(
            $orderNo,
            (string) ($payload['trade_no'] ?? ''),
            $payload['total_amount'] ?? 0,
            $config
        );

        $this->advanceAfterPaid($orderNo);
    }

    /**
     * 扣到期协议。支付宝要求在北京时间 7:00 到 22:00 之间发起，并且只处理扣款日当天和前一天。
     */
    public function renewDueAgreements(): array
    {
        $hour = (int) now()->format('G');
        if ($hour < 7 || $hour >= 22) {
            return ['skipped' => 'outside deduct hours', 'success' => 0, 'failed' => 0];
        }

        $success = 0;
        $failed = 0;
        $agreements = AlipayAgreement::query()
            ->where('status', AlipayAgreement::STATUS_NORMAL)
            ->whereNotNull('agreement_no')
            ->whereNotNull('next_deduct_date')
            ->whereDate('next_deduct_date', '<=', now()->toDateString())
            ->whereDate('next_deduct_date', '>=', now()->subDay()->toDateString())
            ->orderBy('id')
            ->get();

        foreach ($agreements as $agreement) {
            try {
                $this->deduct($agreement);
                $success++;
            } catch (\Throwable $e) {
                $failed++;
                $agreement->last_error = mb_substr($e->getMessage(), 0, 255);
                $agreement->save();
                Log::error('支付宝续费扣款失败', [
                    'agreement_id' => $agreement->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return ['success' => $success, 'failed' => $failed];
    }

    /**
     * 把商品扣款周期转成支付宝周期。按天扣款时周期不能小于 7 天，所以周订阅按 7 天计。
     *
     * @return array{period_type: string, period: int}
     *
     * @throws ApiException
     */
    public function periodRule(MemberProduct $product): array
    {
        $cycle = (string) $product->pay_cycle;
        $value = max(1, (int) $product->pay_cycle_val);

        return match ($cycle) {
            MemberProduct::TimeTypeMonth => ['period_type' => 'MONTH', 'period' => $value],
            MemberProduct::TimeTypeYear => ['period_type' => 'MONTH', 'period' => $value * 12],
            MemberProduct::TimeTypeWeek => ['period_type' => 'DAY', 'period' => $value * 7],
            default => throw new ApiException('自动续费周期仅支持月、周、年'),
        };
    }

    /** 计算下次扣款日。按自然月时日期不能超过 28 号，避免有的月份没有对应日期。 */
    public function executeDate(string $periodType, int $period, ?Carbon $from = null): string
    {
        $from = ($from ?: now())->copy();
        $date = $periodType === 'MONTH'
            ? $from->addMonthsNoOverflow($period)
            : $from->addDays($period);

        if ($periodType === 'MONTH' && $date->day > 28) {
            $date->day(28);
        }

        return $date->toDateString();
    }

    /** 续费金额优先用 renewal_price，未填时回退到商品售价。 */
    public function renewalAmount(MemberProduct $product): float
    {
        $renewal = (float) $product->renewal_price;

        return $renewal > 0 ? $renewal : (float) $product->price;
    }

    /**
     * 支付宝限制：单笔续费不超过 100 元，首期实付不能低于续费金额的三分之一。
     *
     * @throws ApiException
     */
    public function assertAmounts(float $firstAmount, float $renewalAmount): void
    {
        if ($renewalAmount < 0.01 || $renewalAmount > 100) {
            throw new ApiException('续费金额须在 0.01 到 100 元之间');
        }
        if ($firstAmount + 0.00001 < $renewalAmount / 3) {
            throw new ApiException('首期支付金额不能低于续费金额的三分之一');
        }
    }

    /**
     * 优先使用下单时选中的通道。续费和下单回退时，再按订单商户和业务应用查找。
     *
     * @throws ApiException
     */
    private function paymentChannel(MemberOrder $order, ?AppPayment $payment = null): AppPayment
    {
        if (!$payment) {
            $query = AppPayment::query()->with('payment')
                ->where('pay_channel', Payment::PAY_CHANNEL_ALIPAY)
                ->where('pay_type', $order->pay_source ?: Payment::PAY_TYPE_APP)
                ->where('app_id', $order->app_id);
            if ($order->mch_id) {
                $query->where('mch_id', $order->mch_id);
            }
            $payment = $query->orderByDesc('status')->orderByDesc('id')->first();
        } elseif (!$payment->relationLoaded('payment')) {
            $payment->load('payment');
        }

        if (!$payment || empty($payment->payment)) {
            throw new ApiException('支付宝配置信息获取失败');
        }

        return $payment;
    }

    private function paymentById(int $paymentId): ?AppPayment
    {
        if ($paymentId <= 0) {
            return null;
        }

        return AppPayment::query()->with('payment')->find($paymentId);
    }

    /**
     * @throws ApiException
     */
    private function paymentConfigFor(MemberOrder $order, string $orderNo): array
    {
        $agreement = AlipayAgreement::query()
            ->where('first_order_no', $orderNo)
            ->orWhere('renew_order_no', $orderNo)
            ->first();
        $payment = $this->paymentChannel($order, $this->paymentById((int) ($agreement->payment_id ?? 0)));

        return Payment::getAlipayConfigByPaymentId($payment->id);
    }

    /**
     * @throws ApiException
     */
    private function productFor(MemberOrder $order): MemberProduct
    {
        $product = MemberProduct::query()->where('id', $order->product_id)->first();
        if (!$product || (int) $product->is_subscribe !== 1) {
            throw new ApiException('订阅产品不存在');
        }

        return $product;
    }

    /**
     * @param array{period_type: string, period: int} $rule
     */
    private function pendingAgreement(MemberOrder $order, MemberProduct $product, AppPayment $payment, array $rule, float $renewalAmount): AlipayAgreement
    {
        $existing = AlipayAgreement::query()
            ->where('user_id', $order->user_id)
            ->where('app_id', $order->app_id)
            ->where('status', AlipayAgreement::STATUS_NORMAL)
            ->first();
        if ($existing) {
            throw new ApiException('已开通自动续费，请勿重复签约');
        }

        $signScene = trim((string) SystemPayment::query()->where('mch_id', $payment->mch_id)->value('alipay_sign_scene'));
        if ($signScene === '') {
            $signScene = self::DEFAULT_SIGN_SCENE;
        }

        // 商户签约号必须唯一，且只能是字母和数字，最长 32 位。订单号本身是数字，前面加 A。
        $agreement = AlipayAgreement::query()->firstOrNew([
            'external_agreement_no' => 'A' . $order->order_no,
        ]);
        $agreement->fill([
            'app_id' => $order->app_id,
            'user_id' => $order->user_id,
            'product_id' => $product->id,
            'payment_id' => $payment->id,
            'alipay_app_id' => $payment->mch_id,
            'first_order_no' => $order->order_no,
            'sign_scene' => $signScene,
            'period_type' => $rule['period_type'],
            'period' => $rule['period'],
            'single_amount' => $renewalAmount,
            'renewal_amount' => $renewalAmount,
            'status' => AlipayAgreement::STATUS_PENDING,
        ]);
        $agreement->save();

        return $agreement;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws ApiException
     */
    private function markSigned(array $payload): void
    {
        $externalNo = (string) ($payload['external_agreement_no'] ?? '');
        $agreementNo = (string) ($payload['agreement_no'] ?? '');
        if ($externalNo === '' || $agreementNo === '') {
            throw new ApiException('签约通知缺少协议号');
        }

        $agreement = AlipayAgreement::query()->where('external_agreement_no', $externalNo)->first();
        if (!$agreement) {
            throw new ApiException('签约记录不存在');
        }
        if (($payload['app_id'] ?? '') !== '' && $payload['app_id'] !== $agreement->alipay_app_id) {
            throw new ApiException('签约通知的支付宝应用不匹配');
        }

        $agreement->agreement_no = $agreementNo;
        $agreement->status = AlipayAgreement::STATUS_NORMAL;
        $agreement->alipay_user_id = (string) ($payload['alipay_user_id'] ?? $payload['alipay_open_id'] ?? $agreement->alipay_user_id);
        $agreement->signed_at = $agreement->signed_at ?: now();
        $agreement->last_error = null;
        if (!$agreement->next_deduct_date) {
            $agreement->next_deduct_date = $this->executeDate($agreement->period_type, $agreement->period, $this->paidAt($agreement->first_order_no));
        }
        $agreement->save();
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @throws ApiException
     */
    private function markUnsigned(array $payload): void
    {
        $agreement = null;
        if (!empty($payload['agreement_no'])) {
            $agreement = AlipayAgreement::query()->where('agreement_no', $payload['agreement_no'])->first();
        }
        if (!$agreement && !empty($payload['external_agreement_no'])) {
            $agreement = AlipayAgreement::query()->where('external_agreement_no', $payload['external_agreement_no'])->first();
        }
        if (!$agreement) {
            throw new ApiException('解约记录不存在');
        }

        $agreement->status = AlipayAgreement::STATUS_UNSIGN;
        $agreement->unsigned_at = now();
        $agreement->save();
    }

    /** 首期或续费支付成功后，把下次扣款日往后推一个周期。同一订单号只推进一次。 */
    private function advanceAfterPaid(string $orderNo): void
    {
        $agreement = AlipayAgreement::query()
            ->where('first_order_no', $orderNo)
            ->orWhere('renew_order_no', $orderNo)
            ->first();
        if (!$agreement || $agreement->status === AlipayAgreement::STATUS_UNSIGN) {
            return;
        }

        $from = $agreement->renew_order_no === $orderNo && $agreement->next_deduct_date
            ? Carbon::parse($agreement->next_deduct_date)
            : $this->paidAt($orderNo);
        if ($agreement->last_advanced_order_no === $orderNo) {
            return;
        }

        $agreement->next_deduct_date = $this->executeDate($agreement->period_type, $agreement->period, $from);
        $agreement->last_advanced_order_no = $orderNo;
        $agreement->last_error = null;
        $agreement->save();
    }

    private function paidAt(string $orderNo): Carbon
    {
        $payTime = MemberOrder::query()->where('order_no', $orderNo)->value('pay_time');

        return $payTime ? Carbon::createFromTimestamp((int) $payTime) : now();
    }

    /**
     * @throws ApiException
     */
    /** 用已保存的 agreement_no 发起本期扣款。失败原因写回协议，留给下一次定时任务重试。 */
    private function deduct(AlipayAgreement $agreement): void
    {
        $firstOrder = MemberOrder::query()->where('order_no', $agreement->first_order_no)->first();
        if (!$firstOrder || $firstOrder->pay_status !== MemberOrder::PAY_STATUS_PAID) {
            throw new ApiException('首期订单尚未支付');
        }

        $order = $this->renewOrder($agreement, $firstOrder);
        if ($order->pay_status === MemberOrder::PAY_STATUS_PAID) {
            $this->advanceAfterPaid($order->order_no);
            return;
        }

        $payment = $this->paymentChannel($firstOrder, $this->paymentById((int) $agreement->payment_id));
        $client = Payment::getAlipayClient($payment, $order->order_no);
        $result = $client->pay([
            StartPlugin::class,
            AgreementPayPlugin::class,
            FormatPayloadBizContentPlugin::class,
            AddPayloadSignaturePlugin::class,
            AddRadarPlugin::class,
            VerifySignaturePlugin::class,
            ResponsePlugin::class,
            ParserPlugin::class,
        ], [
            'out_trade_no' => $order->order_no,
            'total_amount' => number_format((float) $agreement->renewal_amount, 2, '.', ''),
            'subject' => '会员自动续费',
            '_notify_url' => Payment::alipayNotifyUrl(),
            'agreement_params' => ['agreement_no' => $agreement->agreement_no],
        ]);

        $code = (string) ($result['code'] ?? '');
        if ($code !== '10000') {
            throw new ApiException((string) ($result['sub_msg'] ?? $result['msg'] ?? '支付宝扣款失败'));
        }

        $this->paymentService->paySuccessful(
            $order->order_no,
            (string) ($result['trade_no'] ?? ''),
            $result['total_amount'] ?? $agreement->renewal_amount,
            Payment::getAlipayConfigByPaymentId($payment->id)
        );
        $this->advanceAfterPaid($order->order_no);
    }

    private function renewOrder(AlipayAgreement $agreement, MemberOrder $firstOrder): MemberOrder
    {
        return DB::transaction(function () use ($agreement, $firstOrder) {
            $locked = AlipayAgreement::query()->where('id', $agreement->id)->lockForUpdate()->first();
            if ($locked->renew_order_no) {
                $existing = MemberOrder::query()->where('order_no', $locked->renew_order_no)->first();
                // 同一周期扣款失败时复用未支付订单，避免重复生成订单号。
                if ($existing && $existing->pay_status !== MemberOrder::PAY_STATUS_PAID) {
                    return $existing;
                }
                if ($existing && $existing->pay_status === MemberOrder::PAY_STATUS_PAID
                    && $locked->last_advanced_order_no === $existing->order_no
                    && $locked->next_deduct_date
                    && Carbon::parse($locked->next_deduct_date)->startOfDay()->gt(now()->startOfDay())) {
                    return $existing;
                }
            }

            $orderNo = generateOrderNo($locked->user_id);
            MemberOrder::query()->create([
                'app_id' => $locked->app_id,
                'user_id' => $locked->user_id,
                'type' => MemberOrder::TYPE_SUBSCRIBE,
                'order_no' => $orderNo,
                'member_type' => $firstOrder->member_type,
                'quantity' => $firstOrder->quantity,
                'product_id' => $firstOrder->product_id,
                'product_name' => $firstOrder->product_name,
                'product_price' => $locked->renewal_amount,
                'member_price' => $locked->renewal_amount,
                'pay_type' => Payment::PAY_CHANNEL_ALIPAY,
                'pay_source' => Payment::PAY_TYPE_APP,
                'is_subscribe' => 1,
                'market_channel' => $firstOrder->market_channel,
                'version' => $firstOrder->version,
                'remark' => '支付宝自动续费',
            ]);

            $locked->renew_order_no = $orderNo;
            $locked->save();

            return MemberOrder::query()->where('order_no', $orderNo)->first();
        });
    }
}
