<?php

namespace App\Http\Controllers\Admin\App;

use App\Http\Controllers\Admin\Controller;
use App\Services\Statistics\OperationStatisticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RechargeStatisticsController extends Controller
{
    /**
     * 充值统计汇总卡片数据。
     *
     * 前端充值统计页顶部漏斗指标调用这个接口。
     * registered_users 为注册人数，new_users 为新增人数（与用户统计相同的 UUID 口径），
     * new_recharge_users 为新增充值人数，另有活跃、下单、支付、试用、续费、取消等汇总。
     * 带 version 时：活跃按访问日志按天去重后相加，新增按首次 UUID 版本，注册按注册时应用版本。
     */
    public function summary(Request $request, OperationStatisticsService $service): JsonResponse
    {
        $cutoffTime = $request->validate(['cutoff_time' => 'sometimes|required|date_format:H:i:s'])['cutoff_time'] ?? null;

        return $this->success($service->rechargeSummary($request->only([
            'app_id',
            'app_ids',
            'start_date',
            'end_date',
            'market_channel',
            'version',
        ]), $cutoffTime));
    }

    /**
     * 充值统计趋势图数据。
     *
     * 单日筛选按小时返回，多日筛选按天返回，前端根据 granularity 渲染横轴。
     */
    public function trend(Request $request, OperationStatisticsService $service): JsonResponse
    {
        return $this->success($service->rechargeTrend($request->only([
            'app_id',
            'app_ids',
            'start_date',
            'end_date',
            'metric',
            'market_channel',
            'version',
        ])));
    }
}
