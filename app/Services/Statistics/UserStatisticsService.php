<?php

namespace App\Services\Statistics;

use App\Models\SystemApp;
use App\Models\UmengDailyStat;
use App\Models\UmengUserUuid;
use App\Models\User;
use App\Models\UserAccessLog;
use App\Models\UserStatistic;
use App\Models\UserUuid;
use App\Services\Service;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class UserStatisticsService extends Service
{
    private mixed $redisClient;

    private const STAT_CACHE_TTL = 259200;

    /**
     * 用户活跃统计使用 Redis Set 暂存当天活跃设备/用户标识。
     *
     * Set 天然去重，适合“同一个用户当天多次访问只算一次活跃”的口径；后续定时任务可以把
     * Set 的基数汇总到 user_statistics 日表里，供首页和报表页快速查询。
     */
    public function __construct()
    {
        $this->redisClient = Redis::connection()->client();
    }

    /**
     * 生成指定应用、指定日期、指定渠道的活跃用户 Redis key。
     *
     * 空渠道表示应用合计，key 格式与历史数据保持一致，避免升级当天 Redis 里已有集合失效。
     */
    public function getUserActiveStatKey($appId, $date = null, $marketChannel = ''): string
    {
        $date = $date ?? today()->toDateString();
        $marketChannel = $this->normalizeMarketChannel($marketChannel);
        if ($marketChannel === '') {
            return sprintf('user_active_stat:%s-%s', $appId, $date);
        }

        return sprintf('user_active_stat:%s:%s-%s', $appId, $marketChannel, $date);
    }

    /**
     * 当天出现过的应用市场集合，供定时任务按渠道落库。
     */
    public function getUserActiveChannelIndexKey($appId, $date = null): string
    {
        return sprintf('user_active_stat_channels:%s-%s', $appId, $date ?? today()->toDateString());
    }

    public function getNewUuidStatKey($appId, $date = null, $marketChannel = ''): string
    {
        $date = $date ?? today()->toDateString();
        $marketChannel = $this->normalizeMarketChannel($marketChannel);
        if ($marketChannel === '') {
            return sprintf('user_new_uuid:%s-%s', $appId, $date);
        }

        return sprintf('user_new_uuid:%s:%s-%s', $appId, $marketChannel, $date);
    }

    public function getNewUuidChannelIndexKey($appId, $date = null): string
    {
        return sprintf('user_new_uuid_channels:%s-%s', $appId, $date ?? today()->toDateString());
    }

    /**
     * 记录一次用户活跃。
     *
     * 同时写入应用合计 Set 和渠道 Set，同一 uuid 在同一天多次访问仍只算 1 个活跃。
     */
    public function userActiveStat($uuid, $appId, $marketChannel = ''): void
    {
        $this->addToStatSet($this->getUserActiveStatKey($appId), $uuid);

        $marketChannel = $this->normalizeMarketChannel($marketChannel);
        if ($marketChannel === '') {
            return;
        }

        $this->addToStatSet($this->getUserActiveStatKey($appId, null, $marketChannel), $uuid);
        $this->addToStatSet($this->getUserActiveChannelIndexKey($appId), $marketChannel);
    }

    /**
     * app_info 入口：记当天活跃，并把首次出现的 uuid 记为新增用户。
     */
    public function recordAppInfoVisit($uuid, $appId, $marketChannel = '', $version = ''): void
    {
        $uuid = trim((string)$uuid);
        $appId = (int)$appId;
        if ($uuid === '' || $appId <= 0) {
            return;
        }

        $marketChannel = $this->normalizeMarketChannel($marketChannel);
        $version = trim((string)$version);
        $this->userActiveStat($uuid, $appId, $marketChannel);

        $inserted = UserUuid::query()->insertOrIgnore([
            'app_id' => $appId,
            'uuid' => $uuid,
            'market_channel' => $marketChannel,
            'version' => $version,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (!$inserted) {
            return;
        }

        $this->addToStatSet($this->getNewUuidStatKey($appId), $uuid);
        if ($marketChannel === '') {
            return;
        }

        $this->addToStatSet($this->getNewUuidStatKey($appId, null, $marketChannel), $uuid);
        $this->addToStatSet($this->getNewUuidChannelIndexKey($appId), $marketChannel);
    }

    /**
     * 获取当前应用当天实时活跃人数。
     *
     * 空渠道返回应用合计；指定渠道返回该应用市场的去重人数。
     */
    public function getActiveUserCount($appId, $marketChannel = ''): int
    {
        return (int)$this->redisClient->sCard($this->getUserActiveStatKey($appId, null, $marketChannel));
    }

    public function getNewUuidCount($appId, $marketChannel = ''): int
    {
        return (int)$this->redisClient->sCard($this->getNewUuidStatKey($appId, null, $marketChannel));
    }

    /**
     * 当天已产生过活跃记录的应用市场列表。
     */
    public function getActiveMarketChannels($appId, $date = null): array
    {
        return $this->channelMembers($this->getUserActiveChannelIndexKey($appId, $date));
    }

    public function getNewUuidMarketChannels($appId, $date = null): array
    {
        return $this->channelMembers($this->getNewUuidChannelIndexKey($appId, $date));
    }

    /**
     * 删除指定日期的活跃/新增 UUID 缓存。
     *
     * 定时任务每天会删掉昨天的 key；写入时也会设 3 天过期，避免漏删后 Redis 里临时 Set 一直堆积。
     */
    public function delUserActiveStatKey($appId, $date = null): void
    {
        $date = $date ?? today()->toDateString();
        $keys = [
            $this->getUserActiveStatKey($appId, $date),
            $this->getUserActiveChannelIndexKey($appId, $date),
            $this->getNewUuidStatKey($appId, $date),
            $this->getNewUuidChannelIndexKey($appId, $date),
        ];
        foreach ($this->getActiveMarketChannels($appId, $date) as $marketChannel) {
            $keys[] = $this->getUserActiveStatKey($appId, $date, $marketChannel);
        }
        foreach ($this->getNewUuidMarketChannels($appId, $date) as $marketChannel) {
            $keys[] = $this->getNewUuidStatKey($appId, $date, $marketChannel);
        }

        foreach (array_unique($keys) as $key) {
            $this->redisClient->del($key);
        }
    }

    /**
     * 获取用户趋势图数据。
     *
     * 按日期聚合新增和活跃人数；只读 market_channel 为空的应用合计行，避免与分渠道行加总重复。
     * app_id 为 0 时表示全应用汇总，指定 app_id 时用于单应用看板。
     */
    public function userCharts($days, $appId = 0)
    {
        return UserStatistic::query()->when($appId > 0, function ($query) use ($appId) {
            $query->where('app_id', $appId);
        })
            ->where('market_channel', '')
            ->selectRaw('date, sum(new_users_count) as new_users_count, sum(active_users_count) as active_users_count')
            ->orderBy('date', 'desc')
            ->groupBy('date')
            ->limit($days)
            ->get();
    }

    /**
     * 报表管理-用户统计汇总：活跃用户读日表，新增用户=新增 UUID，注册用户现查 users.reg_time。
     */
    public function reportBasic(array $filter, ?string $cutoffTime = null): array
    {
        [$start, $end, $appId, $marketChannel, $umeng] = $this->reportFilter($filter);
        if ($umeng) {
            return $this->umengSummary($start, $end, $appId, $marketChannel);
        }
        $eventEnd = $cutoffTime !== null && $start->isSameDay($end) ? $end->copy()->setTimeFromTimeString($cutoffTime) : $end;
        $activeUsers = $this->activeUsers($start, $end, $appId, $marketChannel, $umeng);
        $newUsers = $this->newUuidUsers($start, $eventEnd, $appId, $marketChannel, $umeng);
        $registeredUsers = $this->registeredUsers($start, $eventEnd, $appId, $marketChannel, $umeng);

        return [
            'active_users' => $activeUsers,
            'new_users' => $newUsers,
            'registered_users' => $registeredUsers,
            'register_rate' => $this->registerRate($registeredUsers, $newUsers),
        ];
    }

    /**
     * 报表管理-用户统计趋势，按天补齐新增、注册和注册率。
     */
    public function reportTrend(array $filter): array
    {
        [$start, $end, $appId, $marketChannel, $umeng] = $this->reportFilter($filter);
        if ($umeng) {
            return $this->umengTrend($start, $end, $appId, $marketChannel);
        }
        $newRows = $this->newUuidUsersByDate($start, $end, $appId, $marketChannel, $umeng);
        $registeredRows = $this->registeredUsersByDate($start, $end, $appId, $marketChannel, $umeng);

        $activeRows = $umeng ? $this->activeQuery($start, $end, $appId, $marketChannel, true)
            ->selectRaw('date, COUNT(*) as value')->groupBy('date')->pluck('value', 'date') : [];
        $activeValues = [];
        $xAxis = [];
        $newValues = [];
        $registeredValues = [];
        $rateValues = [];
        foreach (CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay()) as $date) {
            $key = $date->format('Y-m-d');
            $newUsers = (int)($newRows[$key] ?? 0);
            $registeredUsers = (int)($registeredRows[$key] ?? 0);
            $xAxis[] = $date->format('m-d');
            if ($umeng) {
                $activeValues[] = (int)($activeRows[$key] ?? 0);
            }
            $newValues[] = $newUsers;
            $registeredValues[] = $registeredUsers;
            $rateValues[] = $this->registerRate($registeredUsers, $newUsers);
        }

        return [
            'xAxis' => $xAxis,
            'series' => [
                ...($umeng ? [['name' => '活跃用户', 'data' => $activeValues]] : []),
                ['name' => '新增用户', 'data' => $newValues],
                ['name' => '注册用户', 'data' => $registeredValues],
                ['name' => '注册率', 'data' => $rateValues],
            ],
        ];
    }

    /**
     * 报表管理-用户统计按应用列表，筛选条件与汇总/趋势一致。
     */
    public function reportByApp(array $filter, ?string $cutoffTime = null): array
    {
        [$start, $end, $appId, $marketChannel, $umeng] = $this->reportFilter($filter);
        if ($umeng) {
            return $this->umengByApp($start, $end, $appId, $marketChannel);
        }
        $eventEnd = $cutoffTime !== null && $start->isSameDay($end) ? $end->copy()->setTimeFromTimeString($cutoffTime) : $end;
        $newByApp = $this->newUuidUsersByApp($start, $eventEnd, $appId, $marketChannel, $umeng);
        $registeredByApp = $this->registeredUsersByApp($start, $eventEnd, $appId, $marketChannel, $umeng);
        $activeByApp = $this->activeUsersByApp($start, $end, $appId, $marketChannel, $umeng);

        $appIds = array_values(array_unique(array_merge(
            array_keys($newByApp),
            array_keys($registeredByApp),
            array_keys($activeByApp)
        )));
        if ($appId > 0) {
            $appIds = [$appId];
        }

        $names = $appIds
            ? SystemApp::query()->whereIn('id', $appIds)->pluck('name', 'id')
            : collect();

        $list = [];
        foreach ($appIds as $id) {
            $newUsers = (int)($newByApp[$id] ?? 0);
            $registeredUsers = (int)($registeredByApp[$id] ?? 0);
            $activeUsers = (int)($activeByApp[$id] ?? 0);
            if ($newUsers === 0 && $registeredUsers === 0 && $activeUsers === 0 && $appId <= 0) {
                continue;
            }
            $list[] = [
                'app_id' => $id,
                'app_name' => (string)($names->get($id) ?? $names->get((string)$id) ?? $id),
                'new_users' => $newUsers,
                'active_users' => $activeUsers,
                'registered_users' => $registeredUsers,
                'register_rate' => $this->registerRate($registeredUsers, $newUsers),
            ];
        }

        usort($list, function (array $left, array $right) {
            return $right['active_users'] <=> $left['active_users']
                ?: $right['new_users'] <=> $left['new_users']
                ?: $right['registered_users'] <=> $left['registered_users']
                ?: $left['app_id'] <=> $right['app_id'];
        });

        return $list;
    }

    /** 所选应用的全部渠道，空渠道日统计是应用合计，不能作为渠道再次累加。 */
    public function reportByChannel(array $filter): array
    {
        [$start, $end, $appId, , $umeng] = $this->reportFilter($filter);
        if ($appId <= 0) {
            return [];
        }
        if ($umeng) {
            return $this->umengByChannel($start, $end, $appId);
        }

        $newRows = $this->channelCounts($this->newUuidQuery($start, $end, $appId, '', $umeng), 'COUNT(*)');
        $registeredRows = $this->channelCounts(
            $this->registeredQuery($start, $end, $appId, '', $umeng),
            'COUNT(*)',
            $umeng ? 'umeng_client_devices.market_channel' : 'users.market_channel'
        );
        $activeRows = $this->channelCounts(
            $this->activeQuery($start, $end, $appId, null, $umeng),
            $this->activeAggregate($umeng)
        );

        $channels = array_unique(array_merge(array_keys($newRows), array_keys($registeredRows), array_keys($activeRows)));
        $list = [];
        foreach ($channels as $channel) {
            $newUsers = $newRows[$channel] ?? 0;
            $registeredUsers = $registeredRows[$channel] ?? 0;
            $list[] = [
                'market_channel' => (string)$channel,
                'channel_name' => SystemApp::marketChannelDisplayName((string)$channel) ?: '未知渠道',
                'active_users' => $activeRows[$channel] ?? 0,
                'new_users' => $newUsers,
                'registered_users' => $registeredUsers,
                'register_rate' => $this->registerRate($registeredUsers, $newUsers),
            ];
        }
        usort($list, fn (array $left, array $right) =>
            $right['active_users'] <=> $left['active_users']
            ?: $right['new_users'] <=> $left['new_users']
            ?: strcmp($left['market_channel'], $right['market_channel'])
        );

        return $list;
    }

    public function reportDevices(array $filter): array
    {
        [$start, $end, $appId, $marketChannel, $umeng] = $this->reportFilter($filter);
        $devices = $this->newUuidQuery($start, $end, $appId, $marketChannel, $umeng);
        $table = $devices->getModel()->getTable();
        $users = User::query()
            ->whereColumn('users.app_id', "{$table}.app_id")
            ->whereColumn('users.uuid', "{$table}.uuid")
            ->where('users.is_del', 0);
        $accounts = (clone $users)->where('users.is_reg', 1);
        $deviceCodes = (clone $users)->whereNotNull('users.device_sn')->where('users.device_sn', '<>', '');
        $access = UserAccessLog::query()
            ->whereColumn('user_access_log.app_id', "{$table}.app_id")
            ->whereColumn('user_access_log.uuid', "{$table}.uuid")
            ->whereColumn('user_access_log.created_at', '>=', "{$table}.created_at");

        $registered = (string) ($filter['registered'] ?? '');
        if ($registered === '1') {
            $devices->whereExists((clone $accounts)->toBase());
        } elseif ($registered === '0') {
            $devices->whereNotExists((clone $accounts)->toBase());
        }

        $keyword = trim((string) ($filter['keyword'] ?? ''));
        if ($keyword !== '') {
            $match = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $devices->where(function (Builder $query) use ($accounts, $deviceCodes, $match, $keyword, $table, $umeng) {
                $query->whereRaw("{$table}.uuid LIKE ? ESCAPE '!'", [$match])
                    ->orWhereExists((clone $deviceCodes)->whereRaw("users.device_sn LIKE ? ESCAPE '!'", [$match])->toBase());
                if ($umeng) {
                    $query->orWhereRaw("{$table}.oaid LIKE ? ESCAPE '!'", [$match]);
                }
                if (ctype_digit($keyword) && strlen($keyword) <= 20) {
                    $query->orWhereExists((clone $accounts)->where('users.id', $keyword)->toBase());
                }
            });
        }

        $page = $devices->select("{$table}.*")->addSelect([
            'registered_user_id' => $accounts->select('users.id')->orderByDesc('users.id')->limit(1),
            'device_code' => $deviceCodes->select('users.device_sn')->orderByDesc('users.id')->limit(1),
            'latest_access_id' => $access->select('user_access_log.id')->orderByDesc('user_access_log.created_at')
                ->orderByDesc('user_access_log.id')->limit(1),
        ])->orderByDesc("{$table}.created_at")->orderByDesc("{$table}.id")
            ->paginate(min(100, max(1, (int) ($filter['limit'] ?? 20))), ['*'], 'page', max(1, (int) ($filter['page'] ?? 1)));

        $rows = $page->getCollection();
        $apps = SystemApp::query()->whereIn('id', $rows->pluck('app_id')->unique())->pluck('name', 'id');
        $logs = UserAccessLog::query()->whereIn('id', $rows->pluck('latest_access_id')->filter())
            ->get(['id', 'os', 'created_at'])->keyBy('id');

        return [
            'count' => $page->total(),
            'list' => $rows->map(function (UserUuid $row) use ($apps, $logs, $umeng) {
                $log = $logs->get($row->latest_access_id);
                return [
                    'id' => (string) $row->id,
                    'uuid' => $row->uuid,
                    'install_id' => $row->device_code,
                    'app_id' => (string) $row->app_id,
                    'app_name' => (string) $apps->get($row->app_id, ''),
                    'market_channel' => $row->market_channel,
                    'channel_name' => SystemApp::marketChannelDisplayName($row->market_channel),
                    'version' => $row->version,
                    'device_model' => null,
                    'os_version' => $log?->os,
                    'user_id' => $row->registered_user_id ? (string) $row->registered_user_id : null,
                    'first_seen_at' => $row->created_at?->toDateTimeString(),
                    'last_seen_at' => ($umeng ? $row->updated_at : ($log?->created_at ?? $row->created_at))?->toDateTimeString(),
                    ...($umeng ? ['oaid' => $row->oaid] : []),
                ];
            })->all(),
        ];
    }

    private function channelCounts($query, string $aggregate, string $column = 'market_channel'): array
    {
        $rows = $query->selectRaw("{$column} as report_channel, {$aggregate} as value")
            ->groupBy($column)->pluck('value', 'report_channel');
        $counts = [];
        foreach ($rows as $channel => $value) {
            $channel = $this->normalizeMarketChannel($channel);
            $channel = SystemApp::marketChannelAliases($channel)[0] ?? $channel;
            $counts[$channel] = ($counts[$channel] ?? 0) + (int)$value;
        }

        return $counts;
    }

    private function reportFilter(array $filter): array
    {
        $start = Carbon::today();
        $end = Carbon::today();
        $data = trim((string)($filter['data'] ?? ''));
        if ($data !== '' && preg_match('#(\d{4}[/-]\d{1,2}[/-]\d{1,2}).*?(\d{4}[/-]\d{1,2}[/-]\d{1,2})#', $data, $matches)) {
            $start = Carbon::parse(str_replace('/', '-', $matches[1]));
            $end = Carbon::parse(str_replace('/', '-', $matches[2]));
        } else {
            if (!empty($filter['start_date'])) {
                $start = Carbon::parse($filter['start_date']);
            }
            if (!empty($filter['end_date'])) {
                $end = Carbon::parse($filter['end_date']);
            }
        }

        if ($start->greaterThan($end)) {
            [$start, $end] = [$end, $start];
        }

        $marketChannel = strtolower(trim((string)($filter['market_channel'] ?? '')));
        if ($marketChannel === 'all') {
            $marketChannel = '';
        }

        return [$start->startOfDay(), $end->endOfDay(), (int)($filter['app_id'] ?? 0), $marketChannel, ($filter['source'] ?? '') === 'umeng'];
    }

    /**
     * 友盟新增、活跃按天相加。注册用户用系统 users.reg_time，注册率 = 系统注册 / 友盟新增。
     * 未选渠道时只读应用合计行，避免和渠道行重复累计。
     */
    private function umengSummary(Carbon $start, Carbon $end, int $appId, string $marketChannel): array
    {
        $row = $this->umengStatsQuery($start, $end, $appId, $marketChannel)
            ->selectRaw('COALESCE(SUM(new_users), 0) as new_users, COALESCE(SUM(active_users), 0) as active_users')
            ->first();
        $newUsers = (int) ($row->new_users ?? 0);
        $registeredUsers = $this->registeredUsers($start, $end, $appId, $marketChannel, false);

        return [
            'active_users' => (int) ($row->active_users ?? 0),
            'new_users' => $newUsers,
            'registered_users' => $registeredUsers,
            'register_rate' => $this->registerRate($registeredUsers, $newUsers),
        ];
    }

    private function umengTrend(Carbon $start, Carbon $end, int $appId, string $marketChannel): array
    {
        $rows = [];
        $stats = $this->umengStatsQuery($start, $end, $appId, $marketChannel)
            ->selectRaw('stat_date, SUM(new_users) as new_users, SUM(active_users) as active_users')
            ->groupBy('stat_date')
            ->get();
        foreach ($stats as $row) {
            $rows[$this->statDateKey($row->stat_date)] = $row;
        }

        $registeredRows = $this->registeredUsersByDate($start, $end, $appId, $marketChannel, false);
        $xAxis = [];
        $activeValues = [];
        $newValues = [];
        $registeredValues = [];
        $rateValues = [];
        foreach (CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay()) as $date) {
            $key = $date->format('Y-m-d');
            $newUsers = (int) ($rows[$key]->new_users ?? 0);
            $registeredUsers = (int) ($registeredRows[$key] ?? 0);
            $xAxis[] = $date->format('m-d');
            $activeValues[] = (int) ($rows[$key]->active_users ?? 0);
            $newValues[] = $newUsers;
            $registeredValues[] = $registeredUsers;
            $rateValues[] = $this->registerRate($registeredUsers, $newUsers);
        }

        return [
            'xAxis' => $xAxis,
            'series' => [
                ['name' => '活跃用户', 'data' => $activeValues],
                ['name' => '新增用户', 'data' => $newValues],
                ['name' => '注册用户', 'data' => $registeredValues],
                ['name' => '注册率', 'data' => $rateValues],
            ],
        ];
    }

    private function umengByApp(Carbon $start, Carbon $end, int $appId, string $marketChannel): array
    {
        $stats = $this->umengStatsQuery($start, $end, $appId, $marketChannel)
            ->selectRaw('app_id, SUM(new_users) as new_users, SUM(active_users) as active_users')
            ->groupBy('app_id')
            ->get();
        $byApp = [];
        foreach ($stats as $row) {
            $byApp[(int) $row->app_id] = $row;
        }
        $registeredByApp = $this->registeredUsersByApp($start, $end, $appId, $marketChannel, false);
        $appIds = $appId > 0 ? [$appId] : array_values(array_unique(array_merge(array_keys($byApp), array_keys($registeredByApp))));
        $names = $appIds
            ? SystemApp::query()->whereIn('id', $appIds)->pluck('name', 'id')
            : collect();

        $list = [];
        foreach ($appIds as $id) {
            $row = $byApp[(int) $id] ?? null;
            $newUsers = (int) ($row->new_users ?? 0);
            $activeUsers = (int) ($row->active_users ?? 0);
            $registeredUsers = (int) ($registeredByApp[(int) $id] ?? 0);
            if ($newUsers === 0 && $activeUsers === 0 && $registeredUsers === 0 && $appId <= 0) {
                continue;
            }
            $list[] = [
                'app_id' => (int) $id,
                'app_name' => (string) ($names->get($id) ?? $names->get((string) $id) ?? $id),
                'new_users' => $newUsers,
                'active_users' => $activeUsers,
                'registered_users' => $registeredUsers,
                'register_rate' => $this->registerRate($registeredUsers, $newUsers),
            ];
        }

        usort($list, fn (array $left, array $right) =>
            $right['active_users'] <=> $left['active_users']
            ?: $right['new_users'] <=> $left['new_users']
            ?: $left['app_id'] <=> $right['app_id']
        );

        return $list;
    }

    private function umengByChannel(Carbon $start, Carbon $end, int $appId): array
    {
        $stats = $this->umengStatsQuery($start, $end, $appId, null)
            ->selectRaw('market_channel, SUM(new_users) as new_users, SUM(active_users) as active_users')
            ->groupBy('market_channel')
            ->get();
        $merged = [];
        foreach ($stats as $row) {
            $channel = $this->normalizeMarketChannel($row->market_channel);
            $channel = SystemApp::marketChannelAliases($channel)[0] ?? $channel;
            if ($channel === '') {
                continue;
            }
            $current = $merged[$channel] ?? ['new_users' => 0, 'active_users' => 0];
            $current['new_users'] += (int) $row->new_users;
            $current['active_users'] += (int) $row->active_users;
            $merged[$channel] = $current;
        }
        $registeredRows = $this->channelCounts(
            $this->registeredQuery($start, $end, $appId, '', false),
            'COUNT(*)',
            'users.market_channel'
        );

        $list = [];
        foreach (array_unique(array_merge(array_keys($merged), array_keys($registeredRows))) as $channel) {
            if ($channel === '') {
                continue;
            }
            $metrics = $merged[$channel] ?? ['new_users' => 0, 'active_users' => 0];
            $registeredUsers = (int) ($registeredRows[$channel] ?? 0);
            $list[] = [
                'market_channel' => (string) $channel,
                'channel_name' => $channel === 'unknown'
                    ? '未知渠道'
                    : (SystemApp::marketChannelDisplayName((string) $channel) ?: '未知渠道'),
                'active_users' => $metrics['active_users'],
                'new_users' => $metrics['new_users'],
                'registered_users' => $registeredUsers,
                'register_rate' => $this->registerRate($registeredUsers, $metrics['new_users']),
            ];
        }
        usort($list, fn (array $left, array $right) =>
            $right['active_users'] <=> $left['active_users']
            ?: $right['new_users'] <=> $left['new_users']
            ?: strcmp($left['market_channel'], $right['market_channel'])
        );

        return $list;
    }

    private function umengStatsQuery(Carbon $start, Carbon $end, int $appId, ?string $marketChannel)
    {
        return UmengDailyStat::query()
            ->forReport($start, $end, $marketChannel)
            ->when($appId > 0, fn ($query) => $query->where('app_id', $appId))
            ->toBase();
    }

    private function statDateKey($date): string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return Carbon::parse((string) $date)->toDateString();
    }

    private function newUuidUsers(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): int
    {
        return (int)$this->newUuidQuery($start, $end, $appId, $marketChannel, $umeng)->count();
    }

    private function newUuidUsersByDate(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): array
    {
        return $this->newUuidQuery($start, $end, $appId, $marketChannel, $umeng)
            ->selectRaw('DATE(created_at) as date_value, COUNT(*) as value')
            ->groupBy('date_value')
            ->pluck('value', 'date_value')
            ->toArray();
    }

    private function newUuidUsersByApp(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): array
    {
        return $this->intKeyedCounts(
            $this->newUuidQuery($start, $end, $appId, $marketChannel, $umeng)
                ->selectRaw('app_id, COUNT(*) as value')
                ->groupBy('app_id')
                ->pluck('value', 'app_id')
                ->toArray()
        );
    }

    private function newUuidQuery(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng)
    {
        return ($umeng ? UmengUserUuid::query() : UserUuid::query())
            ->whereBetween('created_at', [$start, $end])
            ->when($appId > 0, fn ($query) => $query->where('app_id', $appId))
            ->when(
                $marketChannel !== '',
                fn ($query) => $query->whereIn('market_channel', SystemApp::marketChannelAliases($marketChannel))
            );
    }

    private function registeredUsers(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): int
    {
        return (int)$this->registeredQuery($start, $end, $appId, $marketChannel, $umeng)->count();
    }

    private function activeUsers(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): int
    {
        return (int)$this->activeQuery($start, $end, $appId, $marketChannel, $umeng)
            ->selectRaw($this->activeAggregate($umeng) . ' as value')->first()->value;
    }

    private function registeredUsersByDate(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): array
    {
        $rows = $this->registeredQuery($start, $end, $appId, $marketChannel, $umeng)
            ->selectRaw('DATE(FROM_UNIXTIME(reg_time)) as date_value, COUNT(*) as value')
            ->groupBy('date_value')
            ->pluck('value', 'date_value')
            ->toArray();

        $result = [];
        foreach ($rows as $date => $value) {
            $key = $date instanceof \DateTimeInterface
                ? Carbon::instance($date)->format('Y-m-d')
                : Carbon::parse((string)$date)->format('Y-m-d');
            $result[$key] = (int)$value;
        }

        return $result;
    }

    private function registeredUsersByApp(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): array
    {
        return $this->intKeyedCounts(
            $this->registeredQuery($start, $end, $appId, $marketChannel, $umeng)
                ->selectRaw('users.app_id as app_id, COUNT(*) as value')
                ->groupBy('users.app_id')
                ->pluck('value', 'app_id')
                ->toArray()
        );
    }

    private function registeredQuery(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng)
    {
        $query = User::query()
            ->whereBetween('reg_time', [$start->timestamp, $end->timestamp])
            ->when($appId > 0, fn ($query) => $query->where('users.app_id', $appId));
        if ($umeng) {
            return $query->join('umeng_client_devices', function ($join) {
                $join->on('umeng_client_devices.app_id', '=', 'users.app_id')
                    ->on('umeng_client_devices.uuid', '=', 'users.uuid');
            })->where('users.is_reg', 1)->where('users.is_del', 0)
                ->where('umeng_client_devices.created_at', '<=', $end)
                ->when($marketChannel !== '', fn ($query) => $query->whereIn(
                    'umeng_client_devices.market_channel', SystemApp::marketChannelAliases($marketChannel)
                ));
        }

        return $query->when($marketChannel !== '', fn ($users) => $users->whereIn(
            'market_channel', SystemApp::marketChannelAliases($marketChannel)
        ));
    }

    private function activeUsersByApp(Carbon $start, Carbon $end, int $appId, string $marketChannel, bool $umeng): array
    {
        return $this->intKeyedCounts(
            $this->activeQuery($start, $end, $appId, $marketChannel, $umeng)
                ->selectRaw('app_id, ' . $this->activeAggregate($umeng) . ' as value')
                ->groupBy('app_id')
                ->pluck('value', 'app_id')
                ->toArray()
        );
    }

    private function intKeyedCounts(array $rows): array
    {
        $result = [];
        foreach ($rows as $key => $value) {
            $result[(int)$key] = (int)$value;
        }

        return $result;
    }

    private function activeQuery(Carbon $start, Carbon $end, int $appId, ?string $marketChannel, bool $umeng)
    {
        $query = $umeng ? DB::table('umeng_client_activity') : UserStatistic::query()->toBase();
        $query->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->when($appId > 0, fn ($query) => $query->where('app_id', $appId));

        return match ($marketChannel) {
            null => $query->where('market_channel', '<>', ''),
            '' => $query->where('market_channel', ''),
            default => $query->whereIn('market_channel', SystemApp::marketChannelAliases($marketChannel)),
        };
    }

    private function activeAggregate(bool $umeng): string
    {
        return $umeng ? 'COUNT(*)' : 'SUM(active_users_count)';
    }

    private function registerRate(int $registeredUsers, int $newUsers): float
    {
        if ($newUsers <= 0) {
            return 0;
        }

        return round($registeredUsers / $newUsers * 100, 2);
    }

    private function addToStatSet(string $key, $member): void
    {
        $this->redisClient->sAdd($key, $member);
        $this->redisClient->expire($key, self::STAT_CACHE_TTL);
    }

    private function channelMembers(string $key): array
    {
        $members = $this->redisClient->sMembers($key) ?: [];

        return array_values(array_unique(array_filter(array_map([$this, 'normalizeMarketChannel'], $members))));
    }

    private function normalizeMarketChannel($marketChannel): string
    {
        return strtolower(trim((string)$marketChannel));
    }

}
