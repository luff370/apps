<?php

namespace App\Http\Controllers\Admin\App;

use App\Models\AppPayment;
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
        if (!empty($data['id'])) {
            $info = $this->service->get($data['id']);
            if (!$info) {
                return $this->fail(100100);
            }
            // 编辑页历史上没有提交 sort/status，避免保存其他字段时把排序重置为 0、状态重置为启用。
            $data['sort'] = request()->has('sort') ? $data['sort'] : ($info['sort'] ?? 0);
            $data['status'] = request()->has('status') ? $data['status'] : ($info['status'] ?? 1);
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
        $supportVersion = trim((string) $data['support_version']);
        if ($supportVersion !== '' && !preg_match('/^\d+(\.\d+){0,3}$/', $supportVersion)) {
            return $this->fail('支持版本格式不正确，例如 6.5 或 2.6.5');
        }
        $data['support_version'] = $supportVersion === '' ? null : $supportVersion;

        $this->service->save($data);

        return $this->success('保存成功');
    }

    public function show($id)
    {
        $data = $this->service->getRow($id);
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
