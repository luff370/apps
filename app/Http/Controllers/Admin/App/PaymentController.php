<?php

namespace App\Http\Controllers\Admin\App;

use App\Models\AppPayment;
use App\Models\SystemPayment;
use App\Services\App\PaymentService;
use App\Http\Controllers\Admin\Controller;

/**
 * 应用支付管理
 */
class PaymentController extends Controller
{
    public function __construct(PaymentService $service)
    {
        $this->service = $service;
    }

    /**
     * 获取应用支付列表
     */
    public function index()
    {
        $where = $this->getMore([
            ['app_id', ''],
            ['status', ''],
        ]);
        $data = $this->service->getAllByPage($where, ['*'], ['sort' => 'desc', 'id' => 'desc'], ['app', 'payment']);

        return $this->success($data);
    }


    /**
     * 保存新建应用支付
     */
    public function store()
    {
        $data = $this->getMore([
            ['id', 0],
            ['app_id', 0],
            ['mch_id', ''],
            ['pay_app_id', ''],
            ['app_secret', ''],
            ['mini_original_id', ''],
            ['pay_channel', ''],
            ['pay_type', ''],
            ['return_url', ''],
            ['remark', ''],
            ['support_version', ''],
            ['status', 1],
            ['sort', 0],
        ]);
        $isVirtual = $data['pay_type'] === AppPayment::PayTypeMiniVirtual;
        $info = null;
        if (!empty($data['id'])) {
            $info = $this->service->get($data['id']);
            if (!$info) {
                return $this->fail(100100);
            }
            if ($isVirtual !== ($info->pay_type === AppPayment::PayTypeMiniVirtual)) {
                return $this->fail('请新增对应支付类型的配置');
            }
            if ($isVirtual && (int) $info->app_id !== (int) $data['app_id']) {
                return $this->fail('请在目标应用新增小程序虚拟支付配置');
            }
            // 编辑页历史上没有提交 sort/status，避免保存其他字段时把排序重置为 0、状态重置为启用。
            $data['sort'] = request()->has('sort') ? $data['sort'] : ($info['sort'] ?? 0);
            $data['status'] = request()->has('status') ? $data['status'] : ($info['status'] ?? 1);
        }
        $platform = request()->input('platform', $info->platform ?? 'all');
        if (!in_array($platform, ['all', ...array_keys(\App\Models\SystemApp::platformsMap())], true)) {
            return $this->fail('支付平台无效');
        }
        // 虚拟支付每个应用仅一套配置，合并后也可以选择全部平台共用。
        if (!$isVirtual && \App\Support\Services\AppIdentity::batch((int) $data['app_id']) && $platform === 'all') {
            return $this->fail('合并应用请选择具体支付平台');
        }
        if (\Illuminate\Support\Facades\Schema::hasColumn('app_payments', 'platform')) {
            $data['platform'] = $platform;
        }
        $supportVersion = trim((string) $data['support_version']);
        if ($supportVersion !== '' && !preg_match('/^\d+(\.\d+){0,3}$/', $supportVersion)) {
            return $this->fail('支持版本格式不正确，例如 6.5 或 2.6.5');
        }
        $data['support_version'] = $supportVersion === '' ? null : $supportVersion;
        if ($isVirtual && $data['pay_channel'] !== AppPayment::PayChannelWechat) {
            return $this->fail('小程序虚拟支付请选择微信支付渠道');
        }
        $merchantId = $data['mch_id'];
        if (is_int($merchantId)) {
            $merchantId = (string) $merchantId;
        }
        $keepsMerchant = $info && $info->mch_id
            && (int) $info->app_id === (int) $data['app_id']
            && $info->pay_channel === $data['pay_channel'] && $info->pay_type === $data['pay_type']
            && ($merchantId === '' || $merchantId === (string) $info->mch_id);
        if ($keepsMerchant) {
            $merchantId = $info->mch_id;
        } elseif (!is_string($merchantId) || $merchantId === '' || !is_string($data['pay_channel'])
            || !SystemPayment::query()->where(['type' => $data['pay_channel'], 'mch_id' => $merchantId, 'is_enable' => true])->exists()) {
            return $this->fail('请选择已启用的支付通道');
        }
        $data['mch_id'] = $merchantId;

        if ($isVirtual) {
            $input = request()->validate([
                'app_id' => 'required|integer|min:1',
                'pay_app_id' => ['required', 'string', 'max:32', 'regex:/^wx[0-9a-zA-Z]+$/'],
                'virtual_offer_id' => ['required', 'string', 'regex:/^[0-9]{1,32}$/'],
                'virtual_app_secret' => 'nullable|string|max:128',
                'virtual_app_key' => 'nullable|string|max:255',
                'virtual_push_token' => 'nullable|alpha_num:ascii|min:3|max:32',
                'virtual_push_aes_key' => 'nullable|string|size:43',
            ]);
            $this->service->saveVirtual($data, $input);

            return $this->success('保存成功');
        }
        if ($data['pay_channel'] == AppPayment::PayChannelAlipay){
            $data['pay_app_id'] = $data['mch_id'];
        }
        if ($data['pay_channel'] == AppPayment::PayChannelWechat && $data['pay_type'] == AppPayment::PayTypeMini) {
            if (trim((string) $data['pay_app_id']) === '') {
                return $this->fail('请填写小程序 AppID');
            }
            if (empty($data['id']) && trim((string) $data['app_secret']) === '') {
                return $this->fail('请填写小程序 AppSecret');
            }
            if (empty($data['id']) && trim((string) $data['mini_original_id']) === '') {
                return $this->fail('请填写小程序原始ID');
            }
        }
        if (trim((string) $data['app_secret']) === '') {
            unset($data['app_secret']);
        }
        if (trim((string) $data['mini_original_id']) === '') {
            unset($data['mini_original_id']);
        }
        $this->service->save($data);

        return $this->success('保存成功');
    }

    public function show($id)
    {
        $data = $this->service->getRow($id);
        if ($data?->pay_type === AppPayment::PayTypeMiniVirtual) {
            try {
                $settings = $this->service->virtualSettings($data);
            } catch (\App\Exceptions\AdminException $e) {
                return $this->success($data->toArray() + ['virtual_config_error' => $e->getMessage()]);
            }

            return $this->success($data->toArray() + [
                'virtual_offer_id' => $settings['offer_id'] ?? '',
            ]);
        }
        if ($data) {
            $data->makeVisible(['app_secret']);
        }

        return $this->success($data);
    }

    /**
     * 删除应用支付
     */
    public function destroy($id)
    {
        $this->service->delete($id);

        return $this->success(100002);
    }

    /**
     * 修改应用支付状态
     */
    public function setStatus($id, $status)
    {
        if ($status == '' || $id == 0) {
            return $this->fail(100100);
        }
        $this->service->update($id, ['status' => $status]);

        return $this->success(100014);
    }

    /**
     * 修改应用支付排序
     */
    public function setSort($id, $sort)
    {
        if ($sort == '' || $id == 0) {
            return $this->fail(100100);
        }
        $this->service->update($id, ['sort' => $sort]);

        return $this->success(100014);
    }

    public function copy($id)
    {
        $info = $this->service->get($id);
        if (empty($info)) {
            return $this->fail(100100);
        }
        if ($info->pay_type === AppPayment::PayTypeMiniVirtual) {
            $input = request()->validate(
                ['target_app_id' => 'required|integer|min:1'],
                ['target_app_id.required' => '请选择目标应用']
            );
            $this->service->copyVirtual($info, (int) $input['target_app_id']);

            return $this->success('复制成功，新配置默认停用');
        }

        AppPayment::query()->create(
            [
                'app_id' => $info['app_id'],
                'pay_app_id' => $info['pay_app_id'],
                'app_secret' => $info['app_secret'],
                'mini_original_id' => $info['mini_original_id'],
                'mch_id' => $info['mch_id'],
                'pay_type' => $info['pay_type'],
                'pay_channel' => $info['pay_channel'],
                'return_url' => $info['return_url'],
                'notify_url' => $info['notify_url'],
                'status' => 0,
                'sort' => $info['sort'] ?? 0,
                'support_version' => $info['support_version'] ?? null,
            ]
        );

        return $this->success(100021);
    }
}
