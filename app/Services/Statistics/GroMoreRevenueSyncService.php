<?php

namespace App\Services\Statistics;

use App\Models\AppAdRevenueDaily;
use App\Models\SystemApp;
use App\Models\SystemAppPlatform;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Schema;
use Throwable;

class GroMoreRevenueSyncService
{
    private const AD_TYPES = [
        '1' => '信息流',
        '2' => 'banner',
        '3' => '开屏',
        '4' => '插屏',
        '5' => '激励视频',
        '6' => '全屏视频',
        '7' => 'Draw',
        '10' => '插全屏',
    ];

    public function __construct(private GroMoreOpenApiClient $client)
    {
    }

    /**
     * 按日拉取 GroMore 收益并写入广告收益日报。今天走小时级，历史走天级。
     *
     * @return array{apps:int,rows:int,errors:array<int,string>,warnings:array<int,string>}
     */
    public function sync(Carbon $start, Carbon $end, int $appId = 0): array
    {
        if (!$this->client->configured()) {
            throw new \RuntimeException('未配置 GroMore 报表 User ID、Role ID 或 Security Key');
        }

        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();
        $apps = $this->mappedApps($appId);
        $rows = 0;
        $errors = [];
        $warnings = [];

        foreach ($apps as $app) {
            try {
                $rows += $this->syncApp($app, $start, $end);
            } catch (Throwable $exception) {
                $errors[(int) $app['id']] = trim($app['name'] . '：' . $exception->getMessage());
                $this->markFailed((int) $app['id'], $start, $end, $exception->getMessage());
            }
        }

        if ($apps === []) {
            $warnings[] = '没有应用配置 GroMore 应用 ID，未向 GroMore 发起请求';
        }

        return ['apps' => count($apps), 'rows' => $rows, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @return array<int, array{id:int,name:string,site_ids:array<int,string>}>
     */
    public function mappedApps(int $appId = 0): array
    {
        $apps = SystemApp::query()
            ->where('is_del', 0)
            ->when($appId > 0, fn ($query) => $query->where('id', $appId))
            ->get(['id', 'name', 'gromore_app_id']);

        $platformIds = [];
        if (Schema::hasTable('system_app_platforms')) {
            $platformIds = SystemAppPlatform::query()
                ->when($appId > 0, fn ($query) => $query->where('app_id', $appId))
                ->get(['app_id', 'gromore_app_id'])
                ->groupBy('app_id');
        }

        $mapped = [];
        foreach ($apps as $app) {
            $siteIds = [];
            foreach ($platformIds[$app->id] ?? [] as $platform) {
                $siteId = trim((string) $platform->gromore_app_id);
                if ($siteId !== '') {
                    $siteIds[$siteId] = $siteId;
                }
            }
            $appSiteId = trim((string) $app->gromore_app_id);
            if ($appSiteId !== '') {
                $siteIds[$appSiteId] = $appSiteId;
            }
            if ($siteIds === []) {
                continue;
            }
            $mapped[] = [
                'id' => (int) $app->id,
                'name' => (string) $app->name,
                'site_ids' => array_values($siteIds),
            ];
        }

        return $mapped;
    }

    /**
     * @param array{id:int,name:string,site_ids:array<int,string>} $app
     */
    private function syncApp(array $app, Carbon $start, Carbon $end): int
    {
        $written = 0;
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $written += $this->syncAppDate($app, $date->copy()->startOfDay());
        }

        return $written;
    }

    /**
     * @param array{id:int,name:string,site_ids:array<int,string>} $app
     */
    private function syncAppDate(array $app, Carbon $date): int
    {
        $today = Carbon::today();
        $items = $date->isSameDay($today)
            ? $this->hourlyItems($app['site_ids'], $date)
            : $this->dailyItems($app['site_ids'], $date);

        $slots = $this->aggregateSlots($items, $app['site_ids']);
        $this->storeSlots((int) $app['id'], $date, $slots, $date->isSameDay($today));

        return count($slots);
    }

    /**
     * @param array<int, string> $siteIds
     * @return array<int, array<string, mixed>>
     */
    private function dailyItems(array $siteIds, Carbon $date): array
    {
        return $this->client->dailyReport([
            'dimensions' => 'date,site_id,ad_unit_id,ad_unit_type',
            'metrics' => 'req_cnt,ret_cnt,imp_cnt,clk_cnt,revenue,api_revenue',
            'site_ids' => implode(',', $siteIds),
            'start_date' => $date->toDateString(),
            'end_date' => $date->toDateString(),
        ]);
    }

    /**
     * @param array<int, string> $siteIds
     * @return array<int, array<string, mixed>>
     */
    private function hourlyItems(array $siteIds, Carbon $date): array
    {
        $end = $date->isSameDay(Carbon::today())
            ? Carbon::now()->copy()->startOfHour()->addHour()
            : $date->copy()->addDay();

        return $this->client->hourlyReport([
            'dimensions' => 'site_id,adunit_id,adunittype',
            'metric' => 'req_cnt,ret_cnt,imp_cnt,clk_cnt,revenue,api_revenue',
            'site_ids' => implode(',', $siteIds),
            'start_time' => $date->format('Y-m-d 00:00:00'),
            'end_time' => $end->format('Y-m-d H:00:00'),
            'time_zone' => 8,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<int, string> $siteIds
     * @return array<string, array<string, mixed>>
     */
    private function aggregateSlots(array $items, array $siteIds): array
    {
        $allowed = array_fill_keys($siteIds, true);
        $slots = [];

        foreach ($items as $item) {
            $siteId = trim((string) ($item['site_id'] ?? ''));
            if ($siteId === '' || !isset($allowed[$siteId])) {
                continue;
            }

            $slotId = trim((string) ($item['ad_unit_id'] ?? $item['adunit_id'] ?? ''));
            $adTypeCode = trim((string) ($item['ad_unit_type'] ?? $item['adunittype'] ?? ''));
            $key = $slotId . '_' . $adTypeCode;
            $slots[$key] ??= [
                'slot_id' => $slotId,
                'slot_name' => $slotId,
                'ad_type' => self::AD_TYPES[$adTypeCode] ?? $adTypeCode,
                'request_count' => 0,
                'success_count' => 0,
                'show_count' => 0,
                'click_count' => 0,
                'ad_revenue' => 0.0,
                'revenue_source' => 'api',
            ];

            $slots[$key]['request_count'] += (int) ($item['req_cnt'] ?? 0);
            $slots[$key]['success_count'] += (int) ($item['ret_cnt'] ?? 0);
            $slots[$key]['show_count'] += (int) ($item['imp_cnt'] ?? 0);
            $slots[$key]['click_count'] += (int) ($item['clk_cnt'] ?? 0);

            [$revenue, $source] = $this->pickRevenue($item);
            $slots[$key]['ad_revenue'] += $revenue;
            if ($source === 'estimate') {
                $slots[$key]['revenue_source'] = 'estimate';
            }
        }

        return $slots;
    }

    /**
     * @param array<string, mixed> $item
     * @return array{0:float,1:string}
     */
    private function pickRevenue(array $item): array
    {
        $estimate = (float) ($item['revenue'] ?? 0);
        $hasApi = array_key_exists('api_revenue', $item) && $item['api_revenue'] !== '' && $item['api_revenue'] !== null;
        $apiRevenue = $hasApi ? (float) $item['api_revenue'] : 0.0;

        // 联盟 API 收益尚未回传时，天级接口会给出 api_revenue=0，这时先用预估收益。
        if ($apiRevenue > 0) {
            return [$apiRevenue, 'api'];
        }

        return [$estimate, 'estimate'];
    }

    /**
     * @param array<string, array<string, mixed>> $slots
     */
    private function storeSlots(int $appId, Carbon $date, array $slots, bool $hourly): void
    {
        $now = now();
        $kept = [];

        if ($slots === []) {
            $slots[''] = [
                'slot_id' => '',
                'slot_name' => '',
                'ad_type' => '',
                'request_count' => 0,
                'success_count' => 0,
                'show_count' => 0,
                'click_count' => 0,
                'ad_revenue' => 0.0,
                'revenue_source' => 'estimate',
            ];
        }

        foreach ($slots as $slot) {
            $kept[] = (string) $slot['slot_id'];
            $source = $slot['revenue_source'] === 'api' ? 'API收益' : '预估收益';
            $message = ($hourly ? '小时级汇总，' : '天级日报，') . $source;
            if ($slot['slot_id'] === '' && (float) $slot['ad_revenue'] == 0.0 && (int) $slot['show_count'] === 0) {
                $message = '当日无报表数据';
            }
            $status = AppAdRevenueDaily::STATUS_COMPLETED;
            if ($message === '当日无报表数据') {
                $status = AppAdRevenueDaily::STATUS_PARTIAL;
            } elseif (!$hourly && $slot['revenue_source'] !== 'api' && ((float) $slot['ad_revenue'] > 0 || (int) $slot['show_count'] > 0)) {
                $status = AppAdRevenueDaily::STATUS_PARTIAL;
                $message .= '，API收益待回传';
            }

            AppAdRevenueDaily::query()->updateOrCreate(
                [
                    'date' => $date->toDateString(),
                    'app_id' => $appId,
                    'platform' => 'gromore',
                    'slot_id' => (string) $slot['slot_id'],
                ],
                [
                    'platform_name' => 'GroMore',
                    'slot_name' => (string) $slot['slot_name'],
                    'ad_type' => (string) $slot['ad_type'],
                    'request_count' => (int) $slot['request_count'],
                    'success_count' => (int) $slot['success_count'],
                    'show_count' => (int) $slot['show_count'],
                    'click_count' => (int) $slot['click_count'],
                    'ad_revenue' => round((float) $slot['ad_revenue'], 2),
                    'data_status' => $status,
                    'collect_message' => $message,
                    'collected_at' => $now,
                ]
            );
        }

        AppAdRevenueDaily::query()
            ->whereDate('date', $date)
            ->where('app_id', $appId)
            ->where('platform', 'gromore')
            ->whereNotIn('slot_id', $kept)
            ->delete();
    }

    private function markFailed(int $appId, Carbon $start, Carbon $end, string $message): void
    {
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $existing = AppAdRevenueDaily::query()
                ->whereDate('date', $date)
                ->where('app_id', $appId)
                ->where('platform', 'gromore')
                ->get();

            if ($existing->isEmpty()) {
                AppAdRevenueDaily::query()->updateOrCreate(
                    [
                        'date' => $date->toDateString(),
                        'app_id' => $appId,
                        'platform' => 'gromore',
                        'slot_id' => '',
                    ],
                    [
                        'platform_name' => 'GroMore',
                        'data_status' => AppAdRevenueDaily::STATUS_FAILED,
                        'collect_message' => mb_substr($message, 0, 255),
                        'collected_at' => now(),
                    ]
                );
                continue;
            }

            AppAdRevenueDaily::query()
                ->whereDate('date', $date)
                ->where('app_id', $appId)
                ->where('platform', 'gromore')
                ->update([
                    'data_status' => AppAdRevenueDaily::STATUS_FAILED,
                    'collect_message' => mb_substr($message, 0, 255),
                    'collected_at' => now(),
                ]);
        }
    }
}
