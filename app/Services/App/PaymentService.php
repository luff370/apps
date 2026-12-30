<?php

namespace App\Services\App;

use App\Services\Service;
use App\Models\AppPayment;
use App\Models\SystemApp;
use App\Models\SystemPayment;
use App\Dao\App\PaymentDao;
use App\Exceptions\AdminException;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Encryption\DecryptException;

class PaymentService extends Service
{
    /**
     * StoreBrandServices constructor.
     */
    public function __construct(PaymentDao $dao)
    {
        $this->dao = $dao;
    }

    public function save($data)
    {
        if (!empty($data['id'])) {
            return $this->update($data['id'], $data);
        }

        return $this->dao->newQuery()->create($data);
    }

    // 仅后台使用。解密失败不能当成空配置保存，否则会覆盖原来的支付凭据。
    public function virtualSettings(AppPayment $payment): array
    {
        try {
            return $payment->virtual_config ?? [];
        } catch (DecryptException $e) {
            throw new AdminException('虚拟支付配置无法解密，请核对当前环境的 APP_KEY 和原始配置');
        }
    }

    public function saveVirtual(array $data, array $input): void
    {
        DB::transaction(function () use ($data, $input) {
            $app = SystemApp::query()->lockForUpdate()->find($data['app_id']);
            if (!$app) {
                throw new AdminException('请选择有效的所属应用');
            }

            $payment = AppPayment::query()->wechatVirtual()->where('app_id', $app->id)->lockForUpdate()->first();
            if ($payment && $payment->id !== (int) $data['id']) {
                throw new AdminException('该应用已配置小程序虚拟支付，请编辑现有配置');
            }
            if (!$payment && !empty($data['id'])) {
                throw new AdminException('小程序虚拟支付配置已变更，请刷新后重试');
            }

            $payment ??= new AppPayment();
            $settings = $this->virtualSettings($payment);
            $settings['offer_id'] = $input['virtual_offer_id'];
            unset($settings['env']);
            foreach (['app_secret', 'app_key', 'push_token', 'push_aes_key'] as $field) {
                $value = $input['virtual_' . $field] ?? null;
                if ($value !== null && $value !== '') {
                    $settings[$field] = $value;
                }
            }

            if (empty($settings['app_secret']) || empty($settings['app_key'])) {
                throw new AdminException('请填写小程序密钥和现网 AppKey');
            }
            $decoded = base64_decode(($settings['push_aes_key'] ?? '') . '=', true);
            if (empty($settings['push_token']) || $decoded === false || strlen($decoded) !== 32) {
                throw new AdminException('请填写支付成功通知的 Token 和有效的 EncodingAESKey');
            }

            $payment->fill(array_intersect_key($data, array_flip([
                'app_id', 'platform', 'pay_app_id', 'pay_type', 'pay_channel', 'mch_id', 'support_version', 'status', 'sort', 'remark',
            ])));
            $payment->return_url = '';
            $payment->virtual_config = $settings;
            $payment->save();
        }, 3);
    }

    public function copyVirtual(AppPayment $source, int $targetAppId): void
    {
        if (!$source->mch_id || !SystemPayment::query()->where([
            'type' => AppPayment::PayChannelWechat,
            'mch_id' => $source->mch_id,
            'is_enable' => true,
        ])->exists()) {
            throw new AdminException('来源配置关联的支付通道未启用');
        }

        $settings = $this->virtualSettings($source);
        if (empty($settings['offer_id'])) {
            throw new AdminException('来源配置未填写 OfferID');
        }

        $data = [
            'id' => 0,
            'app_id' => $targetAppId,
            'pay_channel' => AppPayment::PayChannelWechat,
            'pay_type' => AppPayment::PayTypeMiniVirtual,
            'status' => false,
        ] + $source->only(['pay_app_id', 'mch_id', 'support_version', 'sort', 'remark']);

        if (isset($source->platform)) {
            $data['platform'] = $source->platform;
        }
        $this->saveVirtual($data, [
            'virtual_offer_id' => $settings['offer_id'],
            'virtual_app_secret' => $settings['app_secret'] ?? null,
            'virtual_app_key' => $settings['app_key'] ?? null,
            'virtual_push_token' => $settings['push_token'] ?? null,
            'virtual_push_aes_key' => $settings['push_aes_key'] ?? null,
        ]);
    }

    public function tidyListData($list)
    {
        $channelsMap = AppPayment::payChannelMap();
        $typesMap = AppPayment::payTypeMap();
        foreach ($list as &$item) {
            $item['platform_name'] = \App\Models\SystemApp::platformsMap()[$item['platform'] ?? 'all'] ?? '全部';
            $item['pay_type_name'] = $typesMap[$item['pay_type']] ?? '';
            $item['pay_channel_name'] = $channelsMap[$item['pay_channel']] ?? '';
        }

        return $list;
    }

    /**
     * 修改协议状态
     *
     * @param int $id
     *
     * @return boolean
     * @throws \App\Exceptions\AdminException
     */
    public function setStatus(int $id, $status): bool
    {
        $info = $this->dao->get($id);
        if (!$info) {
            throw new AdminException(400594);
        }

        $updateData = ['status' => $status];
        $this->dao->update($id, $updateData);

        return true;
    }
}
