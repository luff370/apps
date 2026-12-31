<?php

namespace App\Services\Statistics;

use App\Models\AdAccessLog;
use App\Models\AppAdRevenueDaily;
use App\Models\MemberOrder;
use App\Models\SubscriptionOrder;
use App\Models\SystemApp;
use App\Models\SystemPayment;
use App\Models\UmengDailyStat;
use App\Models\User;
use App\Models\UserAccessLog;
use App\Models\UserStatistic;
use App\Models\UserUuid;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class OperationStatisticsService
{
    private const MONEY_SCALE = 2;

    /**
     * 运营首页聚合指标：日/周/月使用同进度周期对比，避免月中和完整上月比较导致波动失真。
     */
    public function dashboard(array $filter): array
    {
        $trendRange = $filter['trend_range'] ?? '30day';
        $appId = (int)($filter['app_id'] ?? 0);
        $today = Carbon::today();

        return [
            'updated_at' => now()->format('Y-m-d H:i'),
            'summary' => [
                'today' => $this->summaryPeriod($today->copy(), $today->copy(), $today->copy()->subDay(), $today->copy()->subDay(), $appId),
                'week' => $this->summaryPeriod($today->copy()->startOfWeek(), $today->copy(), $today->copy()->subWeek()->startOfWeek(), $today->copy()->subWeek(), $appId),
                'month' => $this->summaryPeriod($today->copy()->startOfMonth(), $today->copy(), $today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow(), $appId),
            ],
            'rankings' => [
                'today_recharge' => $this->rank('recharge', $today->copy(), $today->copy(), $today->copy()->subDay(), $today->copy()->subDay(), $appId),
                'today_ad' => $this->rank('ad', $today->copy(), $today->copy(), $today->copy()->subDay(), $today->copy()->subDay(), $appId),
                'month_recharge' => $this->rank('recharge', $today->copy()->startOfMonth(), $today->copy(), $today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow(), $appId),
                'month_ad' => $this->rank('ad', $today->copy()->startOfMonth(), $today->copy(), $today->copy()->subMonthNoOverflow()->startOfMonth(), $today->copy()->subMonthNoOverflow(), $appId),
            ],
            'trends' => [
                'new_users' => $this->dashboardTrend('new_users', $trendRange, $appId),
                'recharge_revenue' => $this->dashboardTrend('recharge_revenue', $trendRange, $appId),
                'ad_revenue' => $this->dashboardTrend('ad_revenue', $trendRange, $appId),
            ],
        ];
    }

    /**
     * 充值统计汇总：按应用和时间范围计算注册、新增充值、活跃、下单、支付、试用、续费、取消等转化指标。
     */
    public function rechargeSummary(array $filter, ?string $cutoffTime = null): array
    {
        [$start, $end] = $this->dateRange($filter, true);
        $eventEnd = $end->copy()->endOfDay();
        if ($cutoffTime !== null && $start->isSameDay($end)) {
            $eventEnd->setTimeFromTimeString($cutoffTime);
        }
        $rechargeFilter = $this->rechargeFilter($filter);
        $orderQuery = $this->memberOrders($start, $eventEnd, $rechargeFilter);
        $paidOrderQuery = $this->paidMemberOrders($start, $end, $rechargeFilter, $eventEnd);
        $activeUsers = $this->activeUsers($start, $end, $rechargeFilter);
        $registeredUsers = $this->newUsers($start, $end, $rechargeFilter, $eventEnd);
        $newUsers = $this->newUuidUsers($start, $end, $rechargeFilter, $eventEnd);
        $umengUsers = $this->rechargeUmengUsers($start, $end, $rechargeFilter);
        $newRechargeUsers = $this->newRechargeUsers($start, $eventEnd, $rechargeFilter);

        $orderUsers = (clone $orderQuery)->distinct('user_id')->count('user_id');
        $orderCount = (clone $orderQuery)->count();
        $orderAmount = $this->money((clone $orderQuery)->sum('member_price'));
        if ($orderAmount <= 0) {
            $orderAmount = $this->money((clone $orderQuery)->sum('pay_price'));
        }

        $paidUsers = (clone $paidOrderQuery)->distinct('user_id')->count('user_id');
        $paymentAccountStats = $this->paymentAccountStats($paidOrderQuery);

        $trialUsers = $this->trialUsers($start, $eventEnd, $rechargeFilter);
        // renewal_date 是下次计划续订时间，续订仍按整日统计。
        $renew = $this->renewStats($start, $end, $rechargeFilter);
        $cancel = $this->cancelStats($start, $eventEnd, $rechargeFilter);

        return [
            'registered_users' => $registeredUsers,
            'new_users' => $newUsers,
            'new_recharge_users' => $newRechargeUsers,
            'active_users' => $activeUsers,
            'umeng_new_users' => $umengUsers?->new_users,
            'umeng_active_users' => $umengUsers?->active_users,
            'active_index' => $this->rate($activeUsers, max($registeredUsers, 1), false),
            'order_users' => $orderUsers,
            'order_count' => $orderCount,
            'order_amount' => $orderAmount,
            'order_rate' => $this->rate($orderUsers, $activeUsers),
            'order_conversion_rate' => $this->rate($orderUsers, $activeUsers),
            'paid_users' => $paidUsers,
            'paid_count' => array_sum(array_column($paymentAccountStats, 'paid_count')),
            'paid_amount' => $this->money(array_sum(array_column($paymentAccountStats, 'paid_amount'))),
            'payment_account_stats' => $paymentAccountStats,
            'pay_rate' => $this->rate($paidUsers, $activeUsers),
            'pay_conversion_rate' => $this->rate($paidUsers, $orderUsers),
            'trial_users' => $trialUsers,
            'trial_rate' => $this->rate($trialUsers, $activeUsers),
            'renew_users' => $renew['users'],
            'renew_amount' => $renew['amount'],
            'renew_rate' => $this->rate($renew['users'], $trialUsers),
            'cancel_users' => $cancel['users'],
            'cancel_amount' => $cancel['amount'],
            'cancel_rate' => $this->rate($cancel['users'], $trialUsers),
            'renew_cancel_status' => $end->diffInDays(Carbon::today(), false) < 5 ? 'pending' : 'completed',
        ];
    }

    /**
     * 充值趋势：单日按小时聚合，多日按自然日补齐，保证前端折线图没有断点。
     */
    public function rechargeTrend(array $filter): array
    {
        [$start, $end] = $this->dateRange($filter, true);
        $metric = $filter['metric'] ?? 'paid_amount';
        $rechargeFilter = $this->rechargeFilter($filter);

        if ($start->isSameDay($end)) {
            $items = [];
            $rows = $this->paidMemberOrders($start, $end, $rechargeFilter)
                ->selectRaw('HOUR(FROM_UNIXTIME(pay_time)) as hour_value')
                ->selectRaw('COUNT(*) as paid_count')
                ->selectRaw('COUNT(DISTINCT user_id) as paid_users')
                ->selectRaw($this->sumNetPayPriceSql('paid_amount'))
                ->where('pay_time', '>', 0)
                ->groupBy('hour_value')
                ->get()
                ->keyBy('hour_value');

            for ($hour = 0; $hour < 24; $hour++) {
                $row = $rows->get($hour);
                $items[] = [
                    'label' => sprintf('%02d:00', $hour),
                    'value' => $this->metricValue($row, $metric),
                ];
            }

            return ['granularity' => 'hour', 'items' => $items];
        }

        $rows = $this->paidMemberOrders($start, $end, $rechargeFilter)
            ->selectRaw('DATE(FROM_UNIXTIME(pay_time)) as date_value')
            ->selectRaw('COUNT(*) as paid_count')
            ->selectRaw('COUNT(DISTINCT user_id) as paid_users')
            ->selectRaw($this->sumNetPayPriceSql('paid_amount'))
            ->where('pay_time', '>', 0)
            ->groupBy('date_value')
            ->get()
            ->keyBy('date_value');

        $items = [];
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $key = $date->format('Y-m-d');
            $items[] = [
                'label' => $date->format('m-d'),
                'value' => $this->metricValue($rows->get($key), $metric),
            ];
        }

        return ['granularity' => 'day', 'items' => $items];
    }

    /**
     * 营收报表：把用户统计、充值订单、广告收益日报和广告访问日志合并成应用维度日报。
     */
    public function revenueReport(array $filter): array
    {
        // 允许查今天，和用户统计、充值统计同一天范围时新增人数才能对上。
        [$start, $end] = $this->dateRange($filter, true);
        $appKeyword = trim((string)($filter['app_keyword'] ?? ''));
        $appIds = $this->filteredAppIds($appKeyword);
        $platformFilter = $this->csvFilter($filter['ad_platform'] ?? '');
        $statusFilter = $this->csvFilter($filter['data_status'] ?? '');

        if ($appKeyword !== '' && empty($appIds)) {
            return [
                'list' => [],
                'count' => 0,
                'summary' => $this->emptyRevenueSummary(),
                'platform_summary' => [],
            ];
        }

        $apps = $this->apps($appIds);
        $userStats = $this->userStatsRows($start, $end, $appIds);
        $rechargeStats = $this->rechargeRows($start, $end, $appIds);
        $adStats = $this->adRows($start, $end, $appIds);
        $accessStats = $this->adAccessRows($start, $end, $appIds);
        $rows = [];

        foreach (CarbonPeriod::create($start, $end) as $date) {
            $dateText = $date->format('Y-m-d');
            foreach ($apps as $app) {
                $key = $dateText . '_' . $app['id'];
                $user = $userStats[$key] ?? ['new_users' => 0, 'active_users' => 0];
                $rechargeRevenue = $this->money($rechargeStats[$key]['recharge_revenue'] ?? 0);
                $platforms = $this->filterPlatforms($this->buildPlatforms($adStats[$key] ?? [], $accessStats[$key] ?? []), $platformFilter);
                $adSlots = $this->filterSlots($this->buildAdSlots($adStats[$key] ?? [], $accessStats[$key] ?? [], $app, $dateText), $platformFilter);
                $adRevenue = $this->money(array_sum(array_column($platforms, 'ad_revenue')));
                $requestCount = (int)array_sum(array_column($platforms, 'request_count'));
                $successCount = (int)array_sum(array_column($platforms, 'success_count'));
                $showCount = (int)array_sum(array_column($platforms, 'show_count'));
                $clickCount = (int)array_sum(array_column($platforms, 'click_count'));
                $activeUsers = (int)$user['active_users'];
                $totalRevenue = $this->money($adRevenue + $rechargeRevenue);

                $row = [
                    'date' => $dateText,
                    'app_id' => (int)$app['id'],
                    'app_name' => $app['name'],
                    'package_name' => $app['package_name'],
                    'new_users' => (int)$user['new_users'],
                    'umeng_new_users' => (int)$user['new_users'],
                    'active_users' => $activeUsers,
                    'ad_revenue' => $adRevenue,
                    'recharge_revenue' => $rechargeRevenue,
                    'total_revenue' => $totalRevenue,
                    'app_arpu' => $this->money($activeUsers ? $totalRevenue / $activeUsers : 0),
                    'ad_arpu' => $this->money($activeUsers ? $adRevenue / $activeUsers : 0),
                    'recharge_arpu' => $this->money($activeUsers ? $rechargeRevenue / $activeUsers : 0),
                    'ecpm' => $showCount ? $this->number($adRevenue / $showCount * 1000) : 0,
                    'request_count' => $requestCount,
                    'success_count' => $successCount,
                    'show_count' => $showCount,
                    'click_count' => $clickCount,
                    'request_success_rate' => $this->rate($successCount, $requestCount),
                    'show_rate' => $this->rate($showCount, $successCount),
                    'click_rate' => $this->rate($clickCount, $showCount),
                    'data_status' => $this->mergeStatus($platforms),
                    'updated_at' => $this->latestCollectedAt($adStats[$key] ?? []),
                    'platforms' => $platforms,
                    'ad_slots' => $adSlots,
                    'collect_logs' => $this->collectLogs($platforms, $dateText),
                ];

                if ($statusFilter && !in_array($row['data_status'], $statusFilter, true)) {
                    continue;
                }

                $rows[] = $row;
            }
        }

        $rows = $this->sortRevenueRows($rows, $filter);
        $count = count($rows);
        $page = max(1, (int)($filter['page'] ?? 1));
        $limit = max(1, (int)($filter['limit'] ?? 20));
        $summary = $this->revenueSummary($rows);
        $userFilter = $appIds ? ['app_ids' => $appIds] : 0;
        // 新增/活跃不跟广告状态走，直接用和用户统计相同的口径。
        $summary['new_users'] = $this->newUuidUsers($start, $end, $userFilter);
        $summary['active_users'] = $this->activeUsers($start, $end, $userFilter);
        $summary['app_arpu'] = $summary['active_users'] ? $this->money($summary['total_revenue'] / $summary['active_users']) : 0;

        return [
            'list' => array_slice($rows, ($page - 1) * $limit, $limit),
            'count' => $count,
            'summary' => $summary,
            'platform_summary' => $this->platformSummary($rows),
        ];
    }

    /**
     * 报表明细复用同一套统计口径，仅缩小到单日单应用。
     */
    public function revenueDetail(string $date, int $appId): array
    {
        return $this->revenueReport([
            'start_date' => $date,
            'end_date' => $date,
            'app_keyword' => (string)$appId,
            'page' => 1,
            'limit' => 1,
        ])['list'][0] ?? [];
    }

    /**
     * 重新采集会立刻向 GroMore 补拉指定日期和应用的广告收益。
     */
    public function markRecollect(array $data): array
    {
        $date = $this->parseDate($data['date'] ?? null, Carbon::yesterday());
        $appId = (int)($data['app_id'] ?? 0);

        AppAdRevenueDaily::query()
            ->whereDate('date', $date)
            ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId))
            ->update([
                'data_status' => AppAdRevenueDaily::STATUS_COLLECTING,
                'collect_message' => '已标记重新采集',
                'collected_at' => now(),
            ]);

        $sync = app(GroMoreRevenueSyncService::class)->sync($date, $date, $appId);
        $status = $sync['errors'] === []
            ? AppAdRevenueDaily::STATUS_COMPLETED
            : AppAdRevenueDaily::STATUS_FAILED;

        return [
            'date' => $date->format('Y-m-d'),
            'app_id' => $appId,
            'status' => $status,
            'rows' => $sync['rows'],
            'errors' => $sync['errors'],
            'warnings' => $sync['warnings'],
        ];
    }

    /**
     * 广告平台筛选项，和广告收益日报里的平台枚举保持一致。
     */
    public function revenuePlatformOptions(): array
    {
        return array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys(AppAdRevenueDaily::platformMap()), AppAdRevenueDaily::platformMap());
    }

    /**
     * 生成首页一个周期的核心指标，并附带同进度对比值。
     */
    private function summaryPeriod(Carbon $start, Carbon $end, Carbon $compareStart, Carbon $compareEnd, int $appId): array
    {
        $current = $this->periodMetrics($start, $end, $appId);
        $compare = $this->periodMetrics($compareStart, $compareEnd, $appId);

        return [
            'new_users' => $this->metric($current['new_users'], $compare['new_users']),
            'registered_users' => $this->metric($current['registered_users'], $compare['registered_users']),
            'active_users' => $this->metric($current['active_users'], $compare['active_users']),
            'recharge_revenue' => $this->metric($current['recharge_revenue'], $compare['recharge_revenue']),
            'ad_revenue' => $this->metric($current['ad_revenue'], $compare['ad_revenue']),
        ];
    }

    /**
     * 读取一个周期内首页需要的基础指标。
     */
    private function periodMetrics(Carbon $start, Carbon $end, int $appId): array
    {
        return [
            'new_users' => $this->newUuidUsers($start, $end, $appId),
            'registered_users' => $this->newUsers($start, $end, $appId),
            'active_users' => $this->activeUsers($start, $end, $appId),
            'recharge_revenue' => $this->paidMemberOrderAmount($this->paidMemberOrders($start, $end, $appId)),
            'ad_revenue' => $this->money($this->adRevenueQuery($start, $end, $appId)->sum('ad_revenue')),
        ];
    }

    /**
     * 把当前值和对比值格式化成前端指标卡需要的结构。
     */
    private function metric(float|int $value, float|int $compareValue): array
    {
        $growthValue = $this->number($value - $compareValue);

        return [
            'value' => is_float($value) ? $this->money($value) : (int)$value,
            'compare_value' => is_float($compareValue) ? $this->money($compareValue) : (int)$compareValue,
            'growth_value' => $growthValue,
            'growth_rate' => $compareValue ? $this->rate($growthValue, $compareValue) : '',
        ];
    }

    /**
     * 生成应用收入排行榜，支持充值收入和广告收入两种口径。
     */
    private function rank(string $type, Carbon $start, Carbon $end, Carbon $compareStart, Carbon $compareEnd, int $appId): array
    {
        $apps = $this->apps($appId > 0 ? [$appId] : []);
        $current = $type === 'ad'
            ? $this->adRevenueByApp($start, $end, $appId)
            : $this->rechargeByApp($start, $end, $appId);
        $compare = $type === 'ad'
            ? $this->adRevenueByApp($compareStart, $compareEnd, $appId)
            : $this->rechargeByApp($compareStart, $compareEnd, $appId);
        $total = max(array_sum($current), 0.01);
        $list = [];

        foreach ($current as $id => $value) {
            if ($value <= 0) {
                continue;
            }
            $app = $apps[$id] ?? ['id' => $id, 'name' => '', 'package_name' => ''];
            $compareValue = (float)($compare[$id] ?? 0);
            $list[] = [
                'rank' => 0,
                'app_id' => (int)$id,
                'app_name' => $app['name'],
                'package_name' => $app['package_name'],
                'value' => $this->money($value),
                'compare_value' => $this->money($compareValue),
                'growth_rate' => $compareValue ? $this->rate($value - $compareValue, $compareValue) : '',
                'ratio' => $this->rate($value, $total),
            ];
        }

        usort($list, fn ($a, $b) => $b['value'] <=> $a['value']);

        return array_map(function ($item, $index) {
            $item['rank'] = $index + 1;
            return $item;
        }, array_slice($list, 0, 10), array_keys(array_slice($list, 0, 10)));
    }

    /**
     * 首页趋势入口：7天、本月、30天按日聚合，12个月按月聚合。
     */
    private function dashboardTrend(string $metric, string $range, int $appId): array
    {
        if ($range === '12month') {
            return $this->monthlyTrend($metric, $appId);
        }

        $days = match ($range) {
            '7day' => 7,
            'month' => Carbon::today()->day,
            default => 30,
        };
        $end = Carbon::today();
        $start = $end->copy()->subDays($days - 1);
        $compareEnd = $start->copy()->subDay();
        $compareStart = $compareEnd->copy()->subDays($days - 1);
        $current = $this->dailyMetricRows($metric, $start, $end, $appId);
        $compare = $this->dailyMetricRows($metric, $compareStart, $compareEnd, $appId);
        $items = [];

        foreach (CarbonPeriod::create($start, $end) as $index => $date) {
            $key = $date->format('Y-m-d');
            $compareKey = $compareStart->copy()->addDays($index)->format('Y-m-d');
            $value = (float)($current[$key] ?? 0);
            $compareValue = (float)($compare[$compareKey] ?? 0);
            $items[] = [
                'date' => $key,
                'value' => $metric === 'new_users' ? (int)$value : $this->money($value),
                'compare_value' => $metric === 'new_users' ? (int)$compareValue : $this->money($compareValue),
                'growth_rate' => $compareValue ? $this->rate($value - $compareValue, $compareValue) : '',
            ];
        }

        return $items;
    }

    /**
     * 近 12 个月趋势，只展示当前值，不做环比对比。
     */
    private function monthlyTrend(string $metric, int $appId): array
    {
        $start = Carbon::today()->startOfMonth()->subMonths(11);
        $end = Carbon::today()->endOfMonth();
        $rows = $this->monthlyMetricRows($metric, $start, $end, $appId);
        $items = [];

        for ($i = 0; $i < 12; $i++) {
            $date = $start->copy()->addMonths($i);
            $key = $date->format('Y-m');
            $value = (float)($rows[$key] ?? 0);
            $items[] = [
                'date' => $key,
                'value' => $metric === 'new_users' ? (int)$value : $this->money($value),
                'compare_value' => '',
                'growth_rate' => '',
            ];
        }

        return $items;
    }

    /**
     * 按天聚合首页趋势数据。
     *
     * 三类指标来自不同数据源：新增用户来自首次 UUID，广告收益来自广告日报，
     * 充值收益来自支付成功的会员订单。
     */
    private function dailyMetricRows(string $metric, Carbon $start, Carbon $end, int $appId): array
    {
        if ($metric === 'new_users') {
            return UserUuid::query()
                ->selectRaw('DATE(created_at) as date_value, COUNT(*) as value')
                ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
                ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId))
                ->groupBy('date_value')
                ->pluck('value', 'date_value')
                ->toArray();
        }

        if ($metric === 'ad_revenue') {
            return AppAdRevenueDaily::query()
                ->selectRaw('date, SUM(ad_revenue) as value')
                ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
                ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId))
                ->groupBy('date')
                ->pluck('value', 'date')
                ->toArray();
        }

        return $this->paidMemberOrders($start, $end, $appId)
            ->selectRaw('DATE(FROM_UNIXTIME(pay_time)) as date_value')
            ->selectRaw($this->sumNetPayPriceSql('value'))
            ->where('pay_time', '>', 0)
            ->groupBy('date_value')
            ->pluck('value', 'date_value')
            ->toArray();
    }

    /**
     * 按月聚合首页趋势数据，数据源和 dailyMetricRows 保持一致。
     */
    private function monthlyMetricRows(string $metric, Carbon $start, Carbon $end, int $appId): array
    {
        if ($metric === 'new_users') {
            return UserUuid::query()
                ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month_value, COUNT(*) as value")
                ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
                ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId))
                ->groupBy('month_value')
                ->pluck('value', 'month_value')
                ->toArray();
        }

        if ($metric === 'ad_revenue') {
            return AppAdRevenueDaily::query()
                ->selectRaw("DATE_FORMAT(date, '%Y-%m') as month_value, SUM(ad_revenue) as value")
                ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
                ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId))
                ->groupBy('month_value')
                ->pluck('value', 'month_value')
                ->toArray();
        }

        return $this->paidMemberOrders($start, $end, $appId)
            ->selectRaw("DATE_FORMAT(FROM_UNIXTIME(pay_time), '%Y-%m') as month_value")
            ->selectRaw($this->sumNetPayPriceSql('value'))
            ->where('pay_time', '>', 0)
            ->groupBy('month_value')
            ->pluck('value', 'month_value')
            ->toArray();
    }

    /**
     * 营收报表的用户维度行数据。
     *
     * 新增人数与用户统计一致：按 user_uuids 首次出现日期统计；活跃人数仍读日表合计行。
     */
    private function userStatsRows(Carbon $start, Carbon $end, array $appIds): array
    {
        $rows = UserStatistic::query()
            ->selectRaw('date, app_id, SUM(active_users_count) as active_users')
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->where('market_channel', '')
            ->when($appIds, fn (Builder $query) => $query->whereIn('app_id', $appIds))
            ->groupBy('date', 'app_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->date->format('Y-m-d') . '_' . $row->app_id => [
                'new_users' => 0,
                'active_users' => (int)$row->active_users,
            ]])
            ->toArray();

        $newRows = UserUuid::query()
            ->selectRaw('DATE(created_at) as date_value, app_id, COUNT(*) as new_users')
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->when($appIds, fn (Builder $query) => $query->whereIn('app_id', $appIds))
            ->groupBy('date_value', 'app_id')
            ->get();

        foreach ($newRows as $row) {
            $dateValue = $row->date_value instanceof \DateTimeInterface
                ? Carbon::instance($row->date_value)->format('Y-m-d')
                : Carbon::parse((string)$row->date_value)->format('Y-m-d');
            $key = $dateValue . '_' . (int)$row->app_id;
            $rows[$key] ??= ['new_users' => 0, 'active_users' => 0];
            $rows[$key]['new_users'] = (int)$row->new_users;
        }

        return $rows;
    }

    /**
     * 营收报表的充值收入行数据。
     */
    private function rechargeRows(Carbon $start, Carbon $end, array $appIds): array
    {
        return $this->paidMemberOrders($start, $end, 0)
            ->selectRaw('DATE(FROM_UNIXTIME(pay_time)) as date_value, app_id')
            ->selectRaw($this->sumNetPayPriceSql('recharge_revenue'))
            ->where('pay_time', '>', 0)
            ->when($appIds, fn (Builder $query) => $query->whereIn('app_id', $appIds))
            ->groupBy('date_value', 'app_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->date_value . '_' . $row->app_id => [
                'recharge_revenue' => $this->money($row->recharge_revenue),
            ]])
            ->toArray();
    }

    /**
     * 营收报表的广告收益日报行数据。
     */
    private function adRows(Carbon $start, Carbon $end, array $appIds): array
    {
        $rows = AppAdRevenueDaily::query()
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->when($appIds, fn (Builder $query) => $query->whereIn('app_id', $appIds))
            ->get();

        return $rows->groupBy(fn ($row) => $row->date->format('Y-m-d') . '_' . $row->app_id)->toArray();
    }

    /**
     * 广告访问日志按日、应用、平台、广告位聚合，用于广告日报缺数时补充请求和成功数。
     */
    private function adAccessRows(Carbon $start, Carbon $end, array $appIds): array
    {
        $rows = AdAccessLog::query()
            ->selectRaw('DATE(created_at) as date_value, app_id, ad_channel as platform, ad_code as slot_id, ad_type')
            ->selectRaw('COUNT(*) as request_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as success_count', [AdAccessLog::STATUS_SUCCESS])
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->when($appIds, fn (Builder $query) => $query->whereIn('app_id', $appIds))
            ->groupBy('date_value', 'app_id', 'platform', 'slot_id', 'ad_type')
            ->get();

        return $rows->groupBy(fn ($row) => $row->date_value . '_' . $row->app_id)->toArray();
    }

    /**
     * 合并广告收益日报和访问日志，得到平台维度广告指标。
     */
    private function buildPlatforms(array $adRows, array $accessRows): array
    {
        $platforms = [];

        foreach ($adRows as $row) {
            $platform = $row['platform'] ?: 'unknown';
            $platforms[$platform] ??= $this->emptyPlatform($platform, $row['platform_name'] ?? '');
            $platforms[$platform]['platform_name'] = $row['platform_name'] ?: $platforms[$platform]['platform_name'];
            $platforms[$platform]['ad_revenue'] += (float)$row['ad_revenue'];
            $platforms[$platform]['request_count'] += (int)$row['request_count'];
            $platforms[$platform]['success_count'] += (int)$row['success_count'];
            $platforms[$platform]['show_count'] += (int)$row['show_count'];
            $platforms[$platform]['click_count'] += (int)$row['click_count'];
            $platforms[$platform]['data_status'] = $this->worseStatus($platforms[$platform]['data_status'], $row['data_status']);
        }

        foreach ($accessRows as $row) {
            $platform = $row['platform'] ?: 'unknown';
            $platforms[$platform] ??= $this->emptyPlatform($platform);
            if ((int)$platforms[$platform]['request_count'] === 0 && (int)$platforms[$platform]['success_count'] === 0) {
                $platforms[$platform]['request_count'] += (int)$row['request_count'];
                $platforms[$platform]['success_count'] += (int)$row['success_count'];
            }
        }

        return array_values(array_map(fn ($row) => $this->completeAdMetrics($row), $platforms));
    }

    /**
     * 合并广告收益日报和访问日志，得到广告位维度广告指标。
     */
    private function buildAdSlots(array $adRows, array $accessRows, array $app, string $date): array
    {
        $slots = [];

        foreach ($adRows as $row) {
            $key = ($row['platform'] ?: 'unknown') . '_' . ($row['slot_id'] ?: '') . '_' . ($row['ad_type'] ?: '');
            $slots[$key] ??= $this->emptySlot($app, $date, $row['platform'] ?: 'unknown', $row['slot_id'] ?: '', $row['ad_type'] ?: '');
            $slots[$key]['platform_name'] = $row['platform_name'] ?: $slots[$key]['platform_name'];
            $slots[$key]['slot_name'] = $row['slot_name'] ?: $slots[$key]['slot_name'];
            $slots[$key]['request_count'] += (int)$row['request_count'];
            $slots[$key]['success_count'] += (int)$row['success_count'];
            $slots[$key]['show_count'] += (int)$row['show_count'];
            $slots[$key]['click_count'] += (int)$row['click_count'];
            $slots[$key]['ad_revenue'] += (float)$row['ad_revenue'];
        }

        foreach ($accessRows as $row) {
            $key = ($row['platform'] ?: 'unknown') . '_' . ($row['slot_id'] ?: '') . '_' . ($row['ad_type'] ?: '');
            $slots[$key] ??= $this->emptySlot($app, $date, $row['platform'] ?: 'unknown', $row['slot_id'] ?: '', $row['ad_type'] ?: '');
            if ((int)$slots[$key]['request_count'] === 0 && (int)$slots[$key]['success_count'] === 0) {
                $slots[$key]['request_count'] += (int)$row['request_count'];
                $slots[$key]['success_count'] += (int)$row['success_count'];
            }
        }

        return array_values(array_map(fn ($row) => $this->completeAdMetrics($row), $slots));
    }

    /**
     * 构造平台维度的空指标行，后续累加数据时可以直接写字段。
     */
    private function emptyPlatform(string $platform, string $platformName = ''): array
    {
        return [
            'platform' => $platform,
            'platform_name' => $platformName ?: (AppAdRevenueDaily::platformMap()[$platform] ?? $platform),
            'ad_revenue' => 0,
            'ecpm' => 0,
            'request_count' => 0,
            'success_count' => 0,
            'show_count' => 0,
            'click_count' => 0,
            'request_success_rate' => '',
            'show_rate' => '',
            'click_rate' => '',
            'data_status' => AppAdRevenueDaily::STATUS_COMPLETED,
        ];
    }

    /**
     * 构造广告位维度的空指标行。
     */
    private function emptySlot(array $app, string $date, string $platform, string $slotId, string $adType): array
    {
        return [
            'date' => $date,
            'app_id' => (int)$app['id'],
            'app_name' => $app['name'],
            'slot_name' => $slotId,
            'slot_id' => $slotId,
            'ad_type' => $adType,
            'platform' => $platform,
            'platform_name' => AppAdRevenueDaily::platformMap()[$platform] ?? $platform,
            'request_count' => 0,
            'success_count' => 0,
            'request_success_rate' => '',
            'show_count' => 0,
            'show_rate' => '',
            'click_count' => 0,
            'click_rate' => '',
            'ecpm' => 0,
            'ad_revenue' => 0,
        ];
    }

    /**
     * 补齐广告派生指标。
     *
     * eCPM、请求成功率、展示率、点击率都在这里统一计算，避免平台汇总和广告位明细口径不一致。
     */
    private function completeAdMetrics(array $row): array
    {
        $row['ad_revenue'] = $this->money($row['ad_revenue']);
        $row['ecpm'] = (int)$row['show_count'] > 0 ? $this->number($row['ad_revenue'] / $row['show_count'] * 1000) : 0;
        $row['request_success_rate'] = $this->rate((int)$row['success_count'], (int)$row['request_count']);
        $row['show_rate'] = $this->rate((int)$row['show_count'], (int)$row['success_count']);
        $row['click_rate'] = $this->rate((int)$row['click_count'], (int)$row['show_count']);

        return $row;
    }

    /**
     * 生成采集日志展示数据。
     *
     * 当前没有单独采集日志表时，先用平台数据状态合成一份日志，保证前端“查看采集过程”有信息可看。
     */
    private function collectLogs(array $platforms, string $date): array
    {
        return array_map(function ($platform) use ($date) {
            return [
                'created_at' => $date . ' 00:00:00',
                'platform' => $platform['platform'],
                'platform_name' => $platform['platform_name'],
                'status' => $platform['data_status'],
                'status_text' => AppAdRevenueDaily::statusMap()[$platform['data_status']] ?? $platform['data_status'],
                'message' => $platform['data_status'] === AppAdRevenueDaily::STATUS_COMPLETED ? '采集完成' : '请检查采集任务或广告平台配置',
            ];
        }, $platforms);
    }

    /**
     * 汇总营收报表顶部总览。
     */
    private function revenueSummary(array $rows): array
    {
        $summary = $this->emptyRevenueSummary();
        foreach ($rows as $row) {
            $summary['new_users'] += (int)$row['new_users'];
            $summary['active_users'] += (int)$row['active_users'];
            $summary['ad_revenue'] += (float)$row['ad_revenue'];
            $summary['recharge_revenue'] += (float)$row['recharge_revenue'];
        }
        $summary['ad_revenue'] = $this->money($summary['ad_revenue']);
        $summary['recharge_revenue'] = $this->money($summary['recharge_revenue']);
        $summary['total_revenue'] = $this->money($summary['ad_revenue'] + $summary['recharge_revenue']);
        $summary['app_arpu'] = $summary['active_users'] ? $this->money($summary['total_revenue'] / $summary['active_users']) : 0;

        return $summary;
    }

    /**
     * 营收报表空汇总结构。
     */
    private function emptyRevenueSummary(): array
    {
        return [
            'active_users' => 0,
            'new_users' => 0,
            'ad_revenue' => 0,
            'recharge_revenue' => 0,
            'total_revenue' => 0,
            'app_arpu' => 0,
        ];
    }

    /**
     * 汇总营收报表的平台总览。
     */
    private function platformSummary(array $rows): array
    {
        $summary = [];
        foreach ($rows as $row) {
            foreach ($row['platforms'] as $platform) {
                $key = $platform['platform'];
                $summary[$key] ??= $this->emptyPlatform($key, $platform['platform_name']);
                $summary[$key]['ad_revenue'] += (float)$platform['ad_revenue'];
                $summary[$key]['request_count'] += (int)$platform['request_count'];
                $summary[$key]['success_count'] += (int)$platform['success_count'];
                $summary[$key]['show_count'] += (int)$platform['show_count'];
                $summary[$key]['click_count'] += (int)$platform['click_count'];
                $summary[$key]['data_status'] = $this->worseStatus($summary[$key]['data_status'], $platform['data_status']);
            }
        }

        return array_values(array_map(fn ($row) => $this->completeAdMetrics($row), $summary));
    }

    /**
     * 营收报表列表排序。
     *
     * 只允许白名单字段排序，避免前端传入未知字段导致比较异常。
     */
    private function sortRevenueRows(array $rows, array $filter): array
    {
        $field = $filter['sort_field'] ?? 'date';
        $order = ($filter['sort_order'] ?? 'desc') === 'asc' ? 1 : -1;
        $allow = ['date', 'new_users', 'ad_revenue', 'ecpm', 'recharge_revenue', 'app_arpu'];
        if (!in_array($field, $allow, true)) {
            $field = 'date';
        }

        usort($rows, function ($a, $b) use ($field, $order) {
            if ($a[$field] == $b[$field]) {
                return ((int)$a['app_id'] <=> (int)$b['app_id']);
            }

            return ($a[$field] <=> $b[$field]) * $order;
        });

        return $rows;
    }

    /**
     * 按广告平台筛选平台汇总数据。
     */
    private function filterPlatforms(array $platforms, array $platformFilter): array
    {
        if (!$platformFilter) {
            return $platforms;
        }

        return array_values(array_filter($platforms, fn ($platform) => in_array((string)$platform['platform'], $platformFilter, true)));
    }

    /**
     * 按广告平台筛选广告位明细。
     */
    private function filterSlots(array $slots, array $platformFilter): array
    {
        if (!$platformFilter) {
            return $slots;
        }

        return array_values(array_filter($slots, fn ($slot) => in_array((string)$slot['platform'], $platformFilter, true)));
    }

    /**
     * 兼容前端传数组或逗号分隔字符串两种筛选格式。
     */
    private function csvFilter($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value), fn ($item) => $item !== ''));
        }

        return array_values(array_filter(array_map('trim', explode(',', (string)$value)), fn ($item) => $item !== ''));
    }

    /**
     * 充值统计订单维度筛选。
     */
    private function rechargeFilter(array $filter): array
    {
        $marketChannel = trim((string)($filter['market_channel'] ?? ''));
        $version = trim((string)($filter['version'] ?? ''));

        return [
            'app_id' => (int)($filter['app_id'] ?? 0),
            'app_ids' => SystemApp::normalizeIds($filter['app_ids'] ?? []),
            'market_channel' => $marketChannel === 'all' ? '' : $marketChannel,
            'version' => $version === 'all' ? '' : $version,
        ];
    }

    /**
     * 订阅订单没有渠道和版本，筛选时回查会员订单。
     */
    private function hasOrderDimensionFilter(array $filter): bool
    {
        return !empty($filter['market_channel']) || !empty($filter['version']);
    }

    private function applyUserStatisticFilter(Builder $query, array $filter): Builder
    {
        $marketChannel = trim((string)($filter['market_channel'] ?? ''));

        return $this->applyAppFilter($query, $filter)
            ->when(
                $marketChannel !== '',
                fn (Builder $query) => $query->whereIn('market_channel', SystemApp::marketChannelAliases($marketChannel)),
                fn (Builder $query) => $query->where('market_channel', '')
            );
    }

    private function rechargeUmengUsers(Carbon $start, Carbon $end, array $filter): ?UmengDailyStat
    {
        // 友盟日统计只包含应用和渠道维度。
        if ($filter['version'] !== '') {
            return null;
        }

        return UmengDailyStat::query()
            ->forReport($start, $end, $filter['market_channel'])
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->selectRaw('SUM(new_users) as new_users, SUM(active_users) as active_users')
            ->first();
    }

    private function normalizeUserFilter(int|array $filter): array
    {
        if (is_array($filter)) {
            return [
                'app_id' => (int)($filter['app_id'] ?? 0),
                'app_ids' => array_values(array_filter(array_map('intval', $filter['app_ids'] ?? []))),
                'market_channel' => trim((string)($filter['market_channel'] ?? '')),
                'version' => trim((string)($filter['version'] ?? '')),
            ];
        }

        return ['app_id' => $filter, 'app_ids' => [], 'market_channel' => '', 'version' => ''];
    }

    private function applyRechargeFilter(Builder $query, array $filter): Builder
    {
        return $this->applyAppFilter($query, $filter)
            ->when($filter['market_channel'] !== '', fn (Builder $query) => $query->where('market_channel', $filter['market_channel']))
            ->when($filter['version'] !== '', fn (Builder $query) => $query->where('version', $filter['version']));
    }

    private function applyAppFilter(Builder $query, array $filter): Builder
    {
        return $query
            ->when($filter['app_id'] > 0, fn (Builder $query) => $query->where('app_id', $filter['app_id']))
            ->when(!empty($filter['app_ids']), fn (Builder $query) => $query->whereIn('app_id', $filter['app_ids']));
    }

    private function filterSubscriptionByMemberOrder(Builder $query, array $filter): Builder
    {
        return $query->whereExists(function ($subQuery) use ($filter) {
            $subQuery->selectRaw('1')
                ->from('member_orders')
                ->whereRaw('BINARY member_orders.trade_no = BINARY subscription_orders.original_transaction_id')
                ->when($filter['market_channel'] !== '', fn ($query) => $query->where('member_orders.market_channel', $filter['market_channel']))
                ->when($filter['version'] !== '', fn ($query) => $query->where('member_orders.version', $filter['version']));
        });
    }

    /**
     * 新增人数：区间内首次出现的客户端 UUID，口径与用户统计一致。
     * 带版本时按首次出现时写入的 version 筛选，历史空版本不计入。
     */
    private function newUuidUsers(Carbon $start, Carbon $end, int|array $filter, ?Carbon $cutoff = null): int
    {
        $filter = $this->normalizeUserFilter($filter);

        return (int) UserUuid::query()
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $cutoff ?? $end->copy()->endOfDay()])
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->when(
                $filter['market_channel'] !== '',
                fn (Builder $query) => $query->whereIn('market_channel', SystemApp::marketChannelAliases($filter['market_channel']))
            )
            ->when($filter['version'] !== '', fn (Builder $query) => $query->where('version', $filter['version']))
            ->count();
    }

    /**
     * 注册人数：按 users.reg_time 现查，口径与用户统计一致。
     * 带版本时只计注册当时写入的 app_version，历史空版本不计入。
     */
    private function newUsers(Carbon $start, Carbon $end, int|array $filter, ?Carbon $cutoff = null): int
    {
        $filter = $this->normalizeUserFilter($filter);

        return (int) User::query()
            ->whereBetween('reg_time', [$start->copy()->startOfDay()->timestamp, ($cutoff ?? $end->copy()->endOfDay())->timestamp])
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->when(
                $filter['market_channel'] !== '',
                fn (Builder $query) => $query->whereIn('market_channel', SystemApp::marketChannelAliases($filter['market_channel']))
            )
            ->when($filter['version'] !== '', fn (Builder $query) => $query->where('app_version', $filter['version']))
            ->count();
    }

    /**
     * 活跃用户数。
     *
     * 未选版本时只读 user_statistics 日表。未指定渠道时用应用合计行（market_channel 为空），指定渠道时按应用市场筛选。
     * 选了版本时日表没有这一维，改为按天统计 user_access_log 里的去重 uuid 再相加，和日活累加口径一致。
     * 去重用 uuid：app_info 写入时 user_id 多为 0。
     */
    private function activeUsers(Carbon $start, Carbon $end, int|array $filter): int
    {
        $filter = $this->normalizeUserFilter($filter);
        if ($filter['version'] !== '') {
            return $this->activeUsersFromAccessLog($start, $end, $filter);
        }

        return (int) UserStatistic::query()
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->tap(fn (Builder $query) => $this->applyUserStatisticFilter($query, $filter))
            ->sum('active_users_count');
    }

    /**
     * 按版本统计活跃：每一天对 uuid 去重，再把各天相加。
     *
     * 同一个人在多天出现会按天数累计，和日表 SUM(active_users_count) 一致，而不是整段日期只算一次。
     */
    private function activeUsersFromAccessLog(Carbon $start, Carbon $end, array $filter): int
    {
        $dailyCounts = UserAccessLog::query()
            ->where('uuid', '<>', '')
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->where('version', $filter['version'])
            ->when(
                $filter['market_channel'] !== '',
                fn (Builder $query) => $query->whereIn('market_channel', SystemApp::marketChannelAliases($filter['market_channel']))
            )
            ->selectRaw('DATE(created_at) as date_value, COUNT(DISTINCT uuid) as active_users')
            ->groupByRaw('DATE(created_at)')
            ->pluck('active_users');

        return (int) $dailyCounts->sum();
    }

    /**
     * 试用用户数。
     *
     * 同时统计会员订单和订阅订单里的试用记录，覆盖一次性会员和订阅两类业务。
     */
    private function trialUsers(Carbon $start, Carbon $end, array $filter): int
    {
        $member = MemberOrder::query()
            ->where('is_trial_period', 1)
            ->tap(fn (Builder $query) => $this->applyRechargeFilter($query, $filter))
            ->whereBetween('purchase_date', [$start, $end])
            ->distinct('user_id')
            ->count('user_id');

        $subscription = SubscriptionOrder::query()
            ->where('is_trial_period', 1)
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->when($this->hasOrderDimensionFilter($filter), fn (Builder $query) => $this->filterSubscriptionByMemberOrder($query, $filter))
            ->whereBetween('purchase_date', [$start, $end])
            ->distinct('user_id')
            ->count('user_id');

        return $member + $subscription;
    }

    /**
     * 续费用户和续费金额。
     */
    private function renewStats(Carbon $start, Carbon $end, array $filter): array
    {
        $query = SubscriptionOrder::query()
            ->where('status', 'active')
            ->where('is_trial_period', 0)
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->when($this->hasOrderDimensionFilter($filter), fn (Builder $query) => $this->filterSubscriptionByMemberOrder($query, $filter))
            ->whereBetween('renewal_date', [$start->copy()->startOfDay(), $end->copy()->endOfDay()]);

        return [
            'users' => (clone $query)->distinct('user_id')->count('user_id'),
            'amount' => $this->money((clone $query)->sum('pay_amount')),
        ];
    }

    /**
     * 取消订阅用户和关联金额。
     */
    private function cancelStats(Carbon $start, Carbon $end, array $filter): array
    {
        $query = SubscriptionOrder::query()
            ->whereNotNull('cancellation_date')
            ->tap(fn (Builder $query) => $this->applyAppFilter($query, $filter))
            ->when($this->hasOrderDimensionFilter($filter), fn (Builder $query) => $this->filterSubscriptionByMemberOrder($query, $filter))
            ->whereBetween('cancellation_date', [$start, $end]);

        return [
            'users' => (clone $query)->distinct('user_id')->count('user_id'),
            'amount' => $this->money((clone $query)->sum('pay_amount')),
        ];
    }

    /**
     * 新增充值人数：筛选范围内首次支付成功发生在统计区间内的去重用户数。
     *
     * 与支付人数的区别是只计「第一次充值」，不含区间内的复购用户。
     * 带应用市场/版本时，首次充值按同一筛选条件下的订单计算。
     */
    private function newRechargeUsers(Carbon $start, Carbon $end, array $filter): int
    {
        $firstPaid = MemberOrder::query()
            ->select('user_id')
            ->selectRaw('MIN(pay_time) as first_pay_time')
            ->tap(fn (Builder $query) => $this->applyRechargeFilter($query, $filter))
            ->tap(fn (Builder $query) => $this->whereEffectivePaid($query))
            ->where('pay_time', '>', 0)
            ->where('user_id', '>', 0)
            ->groupBy('user_id');

        return (int) DB::query()
            ->fromSub($firstPaid, 'first_paid')
            ->whereBetween('first_pay_time', [
                $start->timestamp,
                $end->timestamp,
            ])
            ->count();
    }

    /**
     * 支付成功且未全额退款的会员订单。
     *
     * paid 和 pay_status 两套字段都兼容。已退款订单不再计入笔数和金额，部分退款仍保留，金额另扣退款。
     */
    private function paidMemberOrders(Carbon $start, Carbon $end, int|array $filter, ?Carbon $cutoff = null): Builder
    {
        $filter = is_array($filter) ? $filter : ['app_id' => $filter, 'market_channel' => '', 'version' => ''];

        return MemberOrder::query()
            ->tap(fn (Builder $query) => $this->applyRechargeFilter($query, $filter))
            ->whereBetween('pay_time', [$start->copy()->startOfDay()->timestamp, ($cutoff ?? $end->copy()->endOfDay())->timestamp])
            ->tap(fn (Builder $query) => $this->whereEffectivePaid($query));
    }

    private function whereEffectivePaid(Builder $query): void
    {
        $query->where(function (Builder $query) {
            $query->where('paid', 1)->orWhere('pay_status', MemberOrder::PAY_STATUS_PAID);
        })->where('refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)
            ->whereRaw('pay_price - COALESCE(refund_price, 0) > 0');
    }

    private function paidMemberOrderAmount(Builder $query): float
    {
        return $this->money($query->selectRaw($this->sumNetPayPriceSql('amount'))->value('amount') ?? 0);
    }

    private function paymentAccountStats(Builder $query): array
    {
        $rows = $query
            ->selectRaw("NULLIF(NULLIF(TRIM(mch_id), ''), '0') as account_no")
            ->selectRaw("COALESCE(pay_type, '') as account_pay_type")
            ->selectRaw('COUNT(*) as paid_count')
            ->selectRaw($this->sumNetPayPriceSql('paid_amount'))
            ->groupBy('account_no', 'account_pay_type')
            ->orderByDesc('paid_count')
            ->orderBy('account_no')
            ->orderBy('account_pay_type')
            ->get();

        $accountNos = $rows->pluck('account_no')->filter()->unique()->values();
        $payments = $accountNos->isEmpty() ? collect() : SystemPayment::query()
            ->with('merchant:id,name')
            ->whereIn('mch_id', $accountNos)
            ->orderBy('id')
            ->get(['type', 'mch_id', 'mer_id', 'name'])
            ->keyBy(fn (SystemPayment $payment) => $payment->type . ':' . $payment->mch_id);
        $payTypeNames = MemberOrder::payTypeMap();

        return $rows->map(function (MemberOrder $row) use ($payments, $payTypeNames) {
            $accountNo = (string)$row->account_no;
            $payType = $row->account_pay_type;
            $payment = $payments->get($payType . ':' . $accountNo);
            $subject = trim((string)$payment?->merchant?->name) ?: trim((string)$payment?->name);

            return [
                'pay_merchant_subject' => $subject ?: '未识别收款账户',
                'pay_merchant_no' => $accountNo,
                'pay_type_name' => $payTypeNames[$payType] ?? $payType,
                'paid_count' => (int)$row->paid_count,
                'paid_amount' => $this->money($row->paid_amount),
            ];
        })->all();
    }

    private function sumNetPayPriceSql(string $alias): string
    {
        $netPayPrice = 'pay_price - COALESCE(refund_price, 0)';

        return "COALESCE(SUM(CASE WHEN {$netPayPrice} > 0 THEN {$netPayPrice} ELSE 0 END), 0) as {$alias}";
    }

    /**
     * 会员订单创建查询，用于下单人数、下单笔数、下单金额等漏斗前置指标。
     */
    private function memberOrders(Carbon $start, Carbon $end, int|array $filter): Builder
    {
        $filter = is_array($filter) ? $filter : ['app_id' => $filter, 'market_channel' => '', 'version' => ''];

        return MemberOrder::query()
            ->tap(fn (Builder $query) => $this->applyRechargeFilter($query, $filter))
            ->whereBetween('created_at', [$start, $end]);
    }

    /**
     * 广告收益日报基础查询。
     */
    private function adRevenueQuery(Carbon $start, Carbon $end, int $appId): Builder
    {
        return AppAdRevenueDaily::query()
            ->whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->when($appId > 0, fn (Builder $query) => $query->where('app_id', $appId));
    }

    /**
     * 按应用汇总充值收入，用于首页排行榜。
     */
    private function rechargeByApp(Carbon $start, Carbon $end, int $appId): array
    {
        return $this->paidMemberOrders($start, $end, $appId)
            ->selectRaw('app_id')
            ->selectRaw($this->sumNetPayPriceSql('value'))
            ->groupBy('app_id')
            ->pluck('value', 'app_id')
            ->map(fn ($value) => (float)$value)
            ->toArray();
    }

    /**
     * 按应用汇总广告收入，用于首页排行榜。
     */
    private function adRevenueByApp(Carbon $start, Carbon $end, int $appId): array
    {
        return $this->adRevenueQuery($start, $end, $appId)
            ->selectRaw('app_id, SUM(ad_revenue) as value')
            ->groupBy('app_id')
            ->pluck('value', 'app_id')
            ->map(fn ($value) => (float)$value)
            ->toArray();
    }

    /**
     * 获取应用基础信息并按 app_id 建索引。
     */
    private function apps(array $appIds = []): array
    {
        return SystemApp::query()
            ->select(['id', 'name', 'package_name'])
            ->where('is_del', 0)
            ->when($appIds, fn (Builder $query) => $query->whereIn('id', $appIds))
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->map(fn ($app) => [
                'id' => (int)$app->id,
                'name' => (string)$app->name,
                'package_name' => (string)$app->package_name,
            ])
            ->toArray();
    }

    /**
     * 根据应用名称、包名或数字 ID 过滤应用。
     */
    private function filteredAppIds(string $keyword): array
    {
        if ($keyword === '') {
            return [];
        }

        return SystemApp::query()
            ->where('is_del', 0)
            ->where(function (Builder $query) use ($keyword) {
                $query->where('name', 'like', '%' . $keyword . '%')
                    ->orWhere('package_name', 'like', '%' . $keyword . '%');
                if (is_numeric($keyword)) {
                    $query->orWhere('id', (int)$keyword);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int)$id)
            ->toArray();
    }

    /**
     * 取一组广告日报里最新的采集时间。
     */
    private function latestCollectedAt(array $rows): string
    {
        $latest = collect($rows)->pluck('collected_at')->filter()->sortDesc()->first();

        return $latest ? Carbon::parse($latest)->format('Y-m-d H:i:s') : '';
    }

    /**
     * 合并平台状态，返回最差状态作为整行数据状态。
     */
    private function mergeStatus(array $platforms): string
    {
        return collect($platforms)->reduce(fn ($status, $platform) => $this->worseStatus($status, $platform['data_status'] ?? ''), AppAdRevenueDaily::STATUS_COMPLETED);
    }

    /**
     * 两个数据状态里取更严重的一个。
     */
    private function worseStatus(string $current, ?string $next): string
    {
        $weight = [
            AppAdRevenueDaily::STATUS_COMPLETED => 1,
            AppAdRevenueDaily::STATUS_COLLECTING => 2,
            AppAdRevenueDaily::STATUS_PARTIAL => 3,
            AppAdRevenueDaily::STATUS_FAILED => 4,
        ];

        return ($weight[$next] ?? 0) > ($weight[$current] ?? 0) ? $next : $current;
    }

    /**
     * 趋势图指标值格式化。
     */
    private function metricValue($row, string $metric): int|float
    {
        if (!$row) {
            return 0;
        }

        return $metric === 'paid_amount' ? $this->money($row->{$metric} ?? 0) : (int)($row->{$metric} ?? 0);
    }

    /**
     * 解析筛选日期范围。
     *
     * $allowToday 为 false 时把结束日期截到昨天（广告收益常用）；用户相关报表传 true，与用户统计同一天范围。
     */
    private function dateRange(array $filter, bool $allowToday = false): array
    {
        $default = $allowToday ? Carbon::today() : Carbon::yesterday();
        $start = $this->parseDate($filter['start_date'] ?? null, $default);
        $end = $this->parseDate($filter['end_date'] ?? null, $start);

        if (!$allowToday && $end->greaterThan(Carbon::yesterday())) {
            $end = Carbon::yesterday();
        }

        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }

        return [$start->startOfDay(), $end->startOfDay()];
    }

    /**
     * 容错解析日期，非法日期使用默认值。
     */
    private function parseDate(?string $value, Carbon $default): Carbon
    {
        try {
            return $value ? Carbon::parse($value)->startOfDay() : $default->copy()->startOfDay();
        } catch (\Throwable) {
            return $default->copy()->startOfDay();
        }
    }

    /**
     * 计算比例，默认返回百分比数值。
     */
    private function rate(float|int $numerator, float|int $denominator, bool $percent = true): float|string
    {
        if (!$denominator) {
            return '';
        }

        $value = $numerator / $denominator;
        if ($percent) {
            $value *= 100;
        }

        return $this->number($value);
    }

    /**
     * 金额统一保留两位小数。
     */
    private function money(float|int|string $value): float
    {
        return round((float)$value, self::MONEY_SCALE);
    }

    /**
     * 普通数值统一保留两位小数。
     */
    private function number(float|int|string $value): float
    {
        return round((float)$value, 2);
    }
}
