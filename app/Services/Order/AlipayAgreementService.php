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

class AlipayAgreementService
{
    public const DEFAULT_SIGN_SCENE = 'INDUSTRY|DEFAULT_SCENE';

    public function __construct(private PaymentService $paymentService)
    {
    }

    public function isSubscribeOrder(MemberOrder $order): bool
    {
        return (int) $order->type === MemberOrder::TYPE_SUBSCRIBE;
    }

    /**
     * @throws ApiException
     */
    public function appPay(MemberOrder $order): string
    {
        $product = $this->productFor($order);
        $rule = $this->periodRule($product);
        $renewalAmount = $this->renewalAmount($product);
        $this->assertAmounts((float) $order->member_price, $renewalAmount);

        $payment = AppPayment::query()
            ->where('pay_channel', Payment::PAY_CHANNEL_ALIPAY)
            ->where('pay_type', Payment::PAY_TYPE_APP)
            ->where('app_id', $order->app_id)
            ->where('status', true)
            ->first();
        if (!$payment) {
            throw new ApiException('支付宝配置信息获取失败');
        }

        $agreement = $this->pendingAgreement($order, $product, $payment, $rule, $renewalAmount);
        $notifyUrl = Payment::alipayNotifyUrl();
        $client = Payment::getAlipayClientByType($order->app_id, Payment::PAY_TYPE_APP, $order->order_no);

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
            'product_code' => 'GENERAL_WITHHOLDING',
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

        $config = Payment::getAlipayConfigByType($order->pay_source ?: Payment::PAY_TYPE_APP, $order->app_id, $orderNo);
        if (($payload['app_id'] ?? '') !== '' && ($payload['app_id'] ?? '') !== $config['app_id']) {
            throw new ApiException('支付宝应用不匹配');
        }

        $this->paymentService->paySuccessful(
            $orderNo,
            (string) ($payload['trade_no'] ?? ''),
            $payload['total_amount'] ?? 0,
            $config
        );

        $this->advanceAfterPaid($orderNo);
    }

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

    public function renewalAmount(MemberProduct $product): float
    {
        $renewal = (float) $product->renewal_price;

        return $renewal > 0 ? $renewal : (float) $product->price;
    }

    /**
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

        $client = Payment::getAlipayClientByType($agreement->app_id, Payment::PAY_TYPE_APP, $order->order_no);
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
            Payment::getAlipayConfigByType(Payment::PAY_TYPE_APP, $agreement->app_id, $order->order_no)
        );
        $this->advanceAfterPaid($order->order_no);
    }

    private function renewOrder(AlipayAgreement $agreement, MemberOrder $firstOrder): MemberOrder
    {
        return DB::transaction(function () use ($agreement, $firstOrder) {
            $locked = AlipayAgreement::query()->where('id', $agreement->id)->lockForUpdate()->first();
            if ($locked->renew_order_no) {
                $existing = MemberOrder::query()->where('order_no', $locked->renew_order_no)->first();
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
