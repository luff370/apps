<?php

namespace App\Services\Statistics;

use App\Models\SystemApp;
use App\Models\SystemAppPlatform;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Throwable;

class UmengStatsSyncService
{
    private array $unmappedChannels = [];

    public function __construct(private UmengOpenApiClient $client)
    {
    }

    /**
     * 拉取闭区间内每个已配置 AppKey 的应用合计和渠道日数据。
     *
     * @return array{apps:int,rows:int,errors:array<int,string>,warnings:array<int,string>}
     */
    public function sync(Carbon $start, Carbon $end, int $appId = 0): array
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();
        $apps = $this->platformApps($appId)
            ->filter(fn ($app) => trim((string) $app->umeng_app_key) !== '')
            ->groupBy('id');

        $rows = 0;
        $errors = [];
        $warnings = [];
        foreach ($apps as $platforms) {
            $app = $platforms->first();
            $keys = $platforms->pluck('umeng_app_key')->map(fn ($key) => trim($key))->unique()->all();
            try {
                [$written, $appWarnings] = $this->syncApp((int) $app->id, $keys, $start, $end);
                $rows += $written;
                foreach ($appWarnings as $warning) {
                    $warnings[] = trim($app->name . '：' . $warning);
                }
            } catch (Throwable $exception) {
                $errors[(int) $app->id] = trim($app->name . '：' . $exception->getMessage());
            }
        }

        return ['apps' => $apps->count(), 'rows' => $rows, 'errors' => $errors, 'warnings' => $warnings];
    }

    private function platformApps(int $appId = 0): \Illuminate\Support\Collection
    {
        $query = SystemApp::query()->where('is_del', 0)
            ->when($appId > 0, fn ($q) => $q->where('id', $appId));
        if (!Schema::hasTable('system_app_platforms')) {
            return $query->get();
        }
        return $query->with('platforms:id,app_id,platform,umeng_app_key')->get()
            ->flatMap(function ($app) {
                return $app->platforms->map(fn ($platform) => (object) [
                    'id' => $app->id,
                    'name' => $app->name,
                    'platform' => $platform->platform,
                    'platform_id' => $platform->id,
                    'umeng_app_key' => $platform->umeng_app_key,
                ]);
            });
    }

    public function normalizeChannel(string $channel): string
    {
        $channel = trim($channel);
        if ($channel === '' || $channel === '未知' || $channel === '-' || strcasecmp($channel, 'unknown') === 0) {
            return 'unknown';
        }

        $lower = strtolower($channel);
        $aliases = array_merge($this->defaultChannelAliases(), config('umeng.channel_aliases', []) ?: []);
        if (isset($aliases[$lower])) {
            return $aliases[$lower];
        }
        if (isset($aliases[$channel])) {
            return $aliases[$channel];
        }

        $map = SystemApp::marketChannelsMap();
        if (isset($map[$lower])) {
            return SystemApp::marketChannelAliases($lower)[0] ?? $lower;
        }
        foreach ($map as $code => $label) {
            if ($channel === $label || $lower === strtolower($label)) {
                return SystemApp::marketChannelAliases($code)[0] ?? $code;
            }
        }

        $canonical = SystemApp::marketChannelAliases($lower)[0] ?? $lower;
        if (isset($map[$canonical])) {
            return $canonical;
        }

        return mb_substr($channel, 0, 128);
    }

    /**
     * 用友盟应用列表按名称和平台自动写入还没填的统计 Key。已有 Key 不覆盖。
     *
     * @return array{bound:array<int,array>,ambiguous:array<int,array>,unmatched:array<int,array>}
     */
    public function bindApps(): array
    {
        $localGroups = [];
        $locals = $this->platformApps();
        foreach ($locals as $app) {
            $localGroups[$this->appMatchKey((string) $app->name, (string) $app->platform)][] = $app;
        }

        $remoteGroups = [];
        foreach ($this->umengApps() as $app) {
            $remoteGroups[$this->appMatchKey($app['name'], $app['platform'])][] = $app;
        }

        $bound = [];
        $ambiguous = [];
        $unmatched = [];
        foreach ($remoteGroups as $key => $remoteApps) {
            $matches = $localGroups[$key] ?? [];
            $platform = $this->normalizePlatform($remoteApps[0]['platform']);
            if ($matches === []) {
                foreach ($remoteApps as $remote) {
                    $unmatched[] = [
                        'umeng_name' => $remote['name'],
                        'platform' => $platform,
                    ];
                }
                continue;
            }
            if (count($remoteApps) !== 1 || count($matches) !== 1) {
                $ambiguous[] = [
                    'umeng_name' => implode('、', array_column($remoteApps, 'name')),
                    'platform' => $platform,
                    'local' => array_map(fn ($app) => ['id' => (int) $app->id, 'name' => (string) $app->name], $matches),
                ];
                continue;
            }

            $remote = $remoteApps[0];
            $local = $matches[0];
            $current = trim((string) $local->umeng_app_key);
            if ($current !== '') {
                if ($current !== $remote['appkey']) {
                    $ambiguous[] = [
                        'umeng_name' => $remote['name'],
                        'platform' => $platform,
                        'local' => [['id' => (int) $local->id, 'name' => (string) $local->name . '（已有其他 Key）']],
                    ];
                }
                continue;
            }

            $updated = DB::transaction(function () use ($local, $remote) {
                $app = DB::table('system_apps')->where('id', $local->id)->lockForUpdate()->first();
                $values = ['umeng_app_key' => $remote['appkey'], 'update_time' => time()];
                if (isset($local->platform_id)) {
                    $changed = DB::table('system_app_platforms')->where('id', $local->platform_id)
                        ->where('umeng_app_key', '')->update($values);
                    if (!$changed || $app->platform !== $local->platform) {
                        return $changed;
                    }
                }
                return DB::table('system_apps')->where('id', $local->id)->where('umeng_app_key', '')->update($values);
            });
            if (!$updated) {
                continue;
            }
            SystemAppPlatform::forgetCache($local->id);
            $bound[] = [
                'id' => (int) $local->id,
                'name' => (string) $local->name,
                'umeng_name' => $remote['name'],
                'platform' => $platform,
            ];
        }

        return ['bound' => $bound, 'ambiguous' => $ambiguous, 'unmatched' => $unmatched];
    }

    private function umengApps(): array
    {
        $page = 1;
        $totalPage = 1;
        $apps = [];
        while ($page <= $totalPage && $page <= 20) {
            $payload = $this->client->call('umeng.uapp.getAppList', [
                'page' => $page,
                'perPage' => 100,
            ]);
            $totalPage = max(1, (int) ($payload['totalPage'] ?? 1));
            foreach ($this->rows($payload, 'appInfos') as $row) {
                $appkey = trim((string) ($row['appkey'] ?? ''));
                $name = trim((string) ($row['name'] ?? ''));
                if ($appkey === '' || $name === '') {
                    continue;
                }
                $apps[] = [
                    'appkey' => $appkey,
                    'name' => $name,
                    'platform' => (string) ($row['platform'] ?? ''),
                ];
            }
            $page++;
        }

        return $apps;
    }

    private function appMatchKey(string $name, string $platform): string
    {
        $name = trim($name);
        $name = preg_replace('/[-_\s]*(android|ios|iphone|harmony|ohos|鸿蒙|安卓|苹果)$/iu', '', $name) ?? $name;
        $name = preg_replace('/\s+/u', '', $name) ?? $name;

        return $this->normalizePlatform($platform) . "\0" . mb_strtolower($name);
    }

    private function defaultChannelAliases(): array
    {
        return [
            'app store' => 'ios',
            'appstore' => 'ios',
            'app_store' => 'ios',
            'ios_appstore' => 'ios',
            'iphone' => 'ios',
            '苹果商店' => 'ios',
            'honor' => 'rongyao',
            '荣耀应用市场' => 'rongyao',
            'ohos' => 'hongmeng',
            'harmony' => 'hongmeng',
            'harmonyos' => 'hongmeng',
            '鸿蒙应用市场' => 'hongmeng',
            '华为应用市场' => 'huawei',
            '华为商店' => 'huawei',
            '小米应用商店' => 'xiaomi',
            '小米商店' => 'xiaomi',
            '应用宝' => 'yingyongbao',
            '腾讯应用宝' => 'yingyongbao',
            'myapp' => 'yingyongbao',
            '百度手机助手' => 'baidu',
            '百度助手' => 'baidu',
            '360手机助手' => '360',
            '360助手' => '360',
            'pp助手' => 'pp',
            'uc助手' => 'uc',
            'google play' => 'google',
            'play' => 'google',
        ];
    }

    private function normalizePlatform(string $platform): string
    {
        return match (strtolower(trim($platform))) {
            'iphone', 'ios' => 'ios',
            'android' => 'android',
            'harmony', 'ohos', 'hongmeng', 'harmonyos' => 'hongmeng',
            default => strtolower(trim($platform)),
        };
    }

    /**
     * @return array{0:int,1:array<int,string>}
     */
    private function syncApp(int $appId, array $appKeys, Carbon $start, Carbon $end): array
    {
        $this->unmappedChannels = [];
        $warnings = [];
        $totals = [];
        foreach ($appKeys as $appKey) {
            $bucket = [];
            foreach ($this->chunks($start, $end) as [$chunkStart, $chunkEnd]) {
                $this->mergeTrend($bucket, $appKey, $chunkStart, $chunkEnd);
            }

            foreach (CarbonPeriod::create($start, $end) as $date) {
                $day = $date->toDateString();
                try {
                    $this->mergeDaily($bucket, $appKey, $day);
                } catch (Throwable $exception) {
                    if (count($appKeys) > 1) {
                        throw $exception;
                    }
                    $warnings[] = $day . ' 应用合计明细未写入：' . $exception->getMessage();
                }
                try {
                    $this->mergeChannels($bucket, $appKey, $day);
                } catch (Throwable $exception) {
                    if (count($appKeys) > 1) {
                        throw $exception;
                    }
                    $warnings[] = $day . ' 渠道数据未写入：' . $exception->getMessage();
                }
            }

            // 同一应用的多个平台按去重后的 AppKey 合计，避免后写入的平台覆盖前一个。
            foreach ($bucket as $key => $metrics) {
                $totals[$key] ??= $this->blankMetrics();
                foreach ($metrics as $field => $value) {
                    $totals[$key][$field] += $value;
                }
            }
        }
        $bucket = $totals;

        $now = now()->toDateTimeString();
        $written = 0;
        DB::transaction(function () use ($bucket, $appId, $now, &$written) {
            foreach ($bucket as $key => $metrics) {
                [$date, $channel] = explode("\0", $key, 2);
                DB::table('umeng_daily_stats')->updateOrInsert(
                    ['stat_date' => $date, 'app_id' => $appId, 'market_channel' => $channel],
                    $metrics + ['synced_at' => $now]
                );
                $written++;
            }
        });

        foreach ($this->unmappedChannels as $raw => $normalized) {
            $warnings[] = "渠道「{$raw}」没有对应的后台渠道，已按「{$normalized}」原样保存";
        }

        return [$written, $warnings];
    }

    private function mergeTrend(array &$bucket, string $appKey, Carbon $start, Carbon $end): void
    {
        $params = [
            'appkey' => $appKey,
            'startDate' => $start->toDateString(),
            'endDate' => $end->toDateString(),
            'periodType' => 'daily',
        ];
        $newUsers = $this->client->call('umeng.uapp.getNewUsers', $params);
        $activeUsers = $this->client->call('umeng.uapp.getActiveUsers', $params);
        foreach ($this->rows($newUsers, 'newUserInfo') as $row) {
            $date = $this->rowDate($row);
            if ($date === null) {
                continue;
            }
            $this->put($bucket, $date, '', ['new_users' => (int) ($row['value'] ?? 0)]);
        }
        foreach ($this->rows($activeUsers, 'activeUserInfo') as $row) {
            $date = $this->rowDate($row);
            if ($date === null) {
                continue;
            }
            $this->put($bucket, $date, '', ['active_users' => (int) ($row['value'] ?? 0)]);
        }
    }

    private function mergeDaily(array &$bucket, string $appKey, string $date): void
    {
        $payload = $this->client->call('umeng.uapp.getDailyData', [
            'appkey' => $appKey,
            'date' => $date,
        ]);
        $daily = $payload['dailyData'] ?? null;
        if (!is_array($daily)) {
            return;
        }
        $this->put($bucket, $date, '', [
            'launches' => (int) ($daily['launches'] ?? 0),
            'total_users' => (int) ($daily['totalUsers'] ?? $daily['totalUser'] ?? 0),
        ]);
    }

    private function mergeChannels(array &$bucket, string $appKey, string $date): void
    {
        $page = 1;
        $totalPage = 1;
        while ($page <= $totalPage && $page <= 50) {
            $payload = $this->client->call('umeng.uapp.getChannelData', [
                'appkey' => $appKey,
                'date' => $date,
                'page' => $page,
                'perPage' => 100,
            ]);
            $totalPage = max(1, (int) ($payload['totalPage'] ?? 1));
            $channelRows = $this->rows($payload, 'channelInfos');
            if ($channelRows === []) {
                $channelRows = $this->rows($payload, 'channelInfo');
            }
            foreach ($channelRows as $row) {
                $rawChannel = trim((string) ($row['channel'] ?? ''));
                $channel = $this->normalizeChannel($rawChannel);
                if ($channel !== 'unknown' && !isset(SystemApp::marketChannelsMap()[$channel])) {
                    $this->unmappedChannels[$rawChannel] = $channel;
                }
                $this->accumulate($bucket, $date, $channel, [
                    'new_users' => (int) ($row['newUser'] ?? $row['newUsers'] ?? 0),
                    'active_users' => (int) ($row['activeUser'] ?? $row['activeUsers'] ?? $row['activityUsers'] ?? 0),
                    'launches' => (int) ($row['launch'] ?? $row['launches'] ?? 0),
                    'total_users' => (int) ($row['totalUser'] ?? $row['totalUsers'] ?? 0),
                ]);
            }
            $page++;
        }
    }

    private function chunks(Carbon $start, Carbon $end): array
    {
        $chunks = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            $chunkEnd = $cursor->copy()->addDays(29);
            if ($chunkEnd->gt($end)) {
                $chunkEnd = $end->copy();
            }
            $chunks[] = [$cursor->copy(), $chunkEnd];
            $cursor = $chunkEnd->copy()->addDay();
        }

        return $chunks;
    }

    private function put(array &$bucket, string $date, string $channel, array $metrics): void
    {
        $key = $date . "\0" . $channel;
        $current = $bucket[$key] ?? $this->blankMetrics();
        foreach ($metrics as $field => $value) {
            $current[$field] = max(0, (int) $value);
        }
        $bucket[$key] = $current;
    }

    private function accumulate(array &$bucket, string $date, string $channel, array $metrics): void
    {
        $key = $date . "\0" . $channel;
        $current = $bucket[$key] ?? $this->blankMetrics();
        foreach (['new_users', 'active_users', 'launches'] as $field) {
            $current[$field] += max(0, (int) ($metrics[$field] ?? 0));
        }
        $current['total_users'] = max($current['total_users'], max(0, (int) ($metrics['total_users'] ?? 0)));
        $bucket[$key] = $current;
    }

    private function blankMetrics(): array
    {
        return ['new_users' => 0, 'active_users' => 0, 'launches' => 0, 'total_users' => 0];
    }

    private function rows(array $payload, string $key): array
    {
        $value = $payload[$key] ?? [];
        if (!is_array($value) || $value === []) {
            return [];
        }
        if (array_is_list($value)) {
            return $value;
        }

        return [$value];
    }

    private function rowDate(array $row): ?string
    {
        $date = trim((string) ($row['date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }

        return $date;
    }
}
