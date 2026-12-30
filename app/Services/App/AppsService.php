<?php

namespace App\Services\App;

use App\Dao\App\AppsDao;
use App\Exceptions\AdminException;
use App\Models\AppAgreement;
use App\Models\AppConfig;
use App\Models\AppVersionPlanTask;
use App\Models\Merchant;
use App\Models\SystemApp;
use App\Models\SystemAppPlatform;
use App\Support\Services\ClientRequestContext;
use Illuminate\Support\Arr;
use App\Services\Service;
use App\Support\Services\AppPackageMap;
use App\Support\Services\FormBuilder;
use App\Support\Services\FormOptions;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 应用service
 * Class AppsService
 */
class AppsService extends Service
{
    /**
     * form表单创建
     *
     * @var FormBuilder
     */
    protected FormBuilder $builder;

    /**
     * StoreBrandServices constructor.
     */
    public function __construct(AppsDao $dao, FormBuilder $builder)
    {
        $this->dao = $dao;
        $this->builder = $builder;
    }

    /**
     * 列表数据处理
     */
    public function tidyListData($list)
    {
        $appIds = collect($list)->pluck('id')->filter()->map(fn($id) => (int)$id)->values()->all();
        $listedTasks = $this->listedVersionTasksByAppIds($appIds);
        $whiteListFilterMap = $this->userWhiteListFilterMap($appIds);

        foreach ($list as &$item) {
            if ($item instanceof SystemApp && $item->relationLoaded('platforms')) {
                $item->makeHidden(['secret_key', ...array_diff(SystemAppPlatform::MIRROR_FIELDS, ['platform', 'package_name'])]);
                foreach ($item->platforms as $platform) {
                    $platform->account_deletion_url = url('account-deletion/' . $platform->package_name);
                }
            }
            $this->applyVersionPlanSnapshot($item, $listedTasks[(int)$item['id']] ?? []);
            $item['user_white_list_filter'] = (int)($whiteListFilterMap[(int)$item['id']] ?? 0);
            $item['account_deletion_url'] = url('account-deletion/' . ($item['package_name'] ?? ''));

            // 域名到期警告
            $item['domain_expired_warning'] = false;
            if (!empty($item['merchant']['domain_expired_date'])) {
                $days = today()->diffInDays($item['merchant']['domain_expired_date']);
                if ($days < 30) {
                    $item['domain_expired_warning'] = true;
                }
            }
        }

        return $list;
    }

    /**
     * 应用详情也需要和版本规划保持同一套“当前在架版本”口径。
     *
     * 应用管理列表、应用详情、版本规划页都会展示渠道版本。如果只在前端用 system_apps.markets
     * 计算，版本规划里已经标记“已上架”的新版本不会同步到外层应用管理。这里在读取应用时把
     * 已上架的版本规划任务覆盖到 markets 快照上，保证各入口看到的版本一致。
     */
    public function getRow($id, array $field = ['*'], array $with = [])
    {
        $row = parent::getRow($id, $field, $with);
        if ($row) {
            $listedTasks = $this->listedVersionTasksByAppIds([(int)$row['id']]);
            $this->applyVersionPlanSnapshot($row, $listedTasks[(int)$row['id']] ?? []);
            $row['account_deletion_url'] = url('account-deletion/' . ($row['package_name'] ?? ''));
        }

        return $row;
    }

    /**
     * 批量读取已上架的版本规划任务。
     *
     * 只读取“已上架”的任务，是因为外层应用管理展示的是当前线上版本；待提交、审核中、
     * 已拒绝等流程状态不应该覆盖线上版本。排序放在 SQL 层，后面按渠道取第一条即可得到
     * 每个应用、每个市场最新的一条已上架记录。
     */
    private function listedVersionTasksByAppIds(array $appIds): array
    {
        $appIds = array_values(array_unique(array_filter(array_map('intval', $appIds))));
        if (!$appIds) {
            return [];
        }

        $rows = AppVersionPlanTask::query()
            ->select('app_version_plan_tasks.*', 'app_version_plans.app_id')
            ->join('app_version_plans', 'app_version_plans.id', '=', 'app_version_plan_tasks.plan_id')
            ->whereIn('app_version_plans.app_id', $appIds)
            ->where('app_version_plan_tasks.status', '已上架')
            ->orderByRaw('COALESCE(app_version_plan_tasks.listed_at, app_version_plan_tasks.updated_at) DESC')
            ->orderByDesc('app_version_plan_tasks.id')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int)$row['app_id']][] = $row;
        }

        return $grouped;
    }

    private function userWhiteListFilterMap(array $appIds): array
    {
        $appIds = array_values(array_unique(array_filter(array_map('intval', $appIds))));
        if (!$appIds) {
            return [];
        }

        return AppConfig::query()
            ->whereIn('app_id', $appIds)
            ->where('channel', 'all')
            ->where('key', AppConfig::USER_WHITE_LIST_FILTER_KEY)
            ->get(['app_id', 'is_enable'])
            ->mapWithKeys(fn($row) => [(int)$row['app_id'] => (int)$row['is_enable']])
            ->all();
    }

    /**
     * 把版本规划任务投影到应用 markets，并计算“APP版本未更天数”。
     *
     * 未更天数的业务含义是：距离 APP 当前线上版本最后一次上架/更新过去了多少天。
     * 因此优先使用已上架任务的 listed_at；没有填写上架日时，才退回任务更新时间。
     */
    private function applyVersionPlanSnapshot(&$app, array $listedTasks): void
    {
        $markets = $this->marketsByChannel($app['markets'] ?? []);
        $latestVersionUpdatedAt = null;
        $syncedChannels = [];

        foreach ($listedTasks as $task) {
            $channel = (string)$task['market_channel'];
            // 查询已按上架时间、ID 倒序排列，同一市场只取最新的一条。
            if ($channel === '' || isset($syncedChannels[$channel])) {
                continue;
            }

            $versionUpdatedAt = $this->versionUpdatedAt($task['listed_at'] ?? null, $task['updated_at'] ?? null);
            $markets[$channel] = array_merge($markets[$channel] ?? [], [
                'market_channel' => $channel,
                'name' => (string)($task['name'] ?? ($markets[$channel]['name'] ?? '')),
                'status' => 1,
                'version' => (string)$task['version'],
                'date' => $versionUpdatedAt ? $versionUpdatedAt->format('Y-m-d') : '',
                'remark' => (string)($task['remark'] ?? ''),
                'source_type' => 'version_plan',
                'source_task_id' => (int)$task['id'],
            ]);
            $syncedChannels[$channel] = true;

            $latestVersionUpdatedAt = $this->maxCarbon($latestVersionUpdatedAt, $versionUpdatedAt);
        }

        foreach ($markets as $market) {
            if ((int)($market['status'] ?? 0) !== 1) {
                continue;
            }
            $latestVersionUpdatedAt = $this->maxCarbon(
                $latestVersionUpdatedAt,
                $this->parseDateTime($market['date'] ?? null)
            );
        }

        $app['markets'] = array_values($markets);
        $app['last_version_update_at'] = $latestVersionUpdatedAt ? $latestVersionUpdatedAt->format('Y-m-d') : '';
        $app['stale_days'] = $latestVersionUpdatedAt ? $this->staleDaysFrom($latestVersionUpdatedAt) : null;
    }

    /**
     * 按渠道整理 markets，方便版本规划任务按 market_channel 覆盖对应市场。
     */
    private function marketsByChannel($markets): array
    {
        $result = [];
        foreach (is_array($markets) ? $markets : [] as $market) {
            if (!is_array($market)) {
                continue;
            }
            $channel = (string)($market['market_channel'] ?? '');
            if ($channel === '') {
                continue;
            }
            $result[$channel] = $market;
        }

        return $result;
    }

    /**
     * 版本更新时间优先取上架日期，未填写时使用任务更新时间兜底。
     */
    private function versionUpdatedAt($listedAt, $updatedAt): ?Carbon
    {
        return $this->parseDateTime($listedAt) ?: $this->parseDateTime($updatedAt);
    }

    private function parseDateTime($value): ?Carbon
    {
        if (empty($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function maxCarbon(?Carbon $left, ?Carbon $right): ?Carbon
    {
        if (!$left) {
            return $right;
        }
        if (!$right) {
            return $left;
        }

        return $right->greaterThan($left) ? $right : $left;
    }

    private function staleDaysFrom(Carbon $versionUpdatedAt): int
    {
        if ($versionUpdatedAt->greaterThan(today())) {
            return 0;
        }

        return (int)$versionUpdatedAt->diffInDays(today());
    }

    /**
     * @throws \App\Exceptions\AdminException
     */
    public function save($data)
    {
        $creating = empty($data['id']);
        $app = DB::transaction(function () use ($data, $creating) {
            $app = $creating ? new SystemApp() : SystemApp::query()
                ->where('is_del', 0)->lockForUpdate()->find($data['id']);
            if (!$app) {
                throw new AdminException('应用不存在');
            }

            $platforms = app(AppPlatformService::class)->prepare($app, $data);
            // 主表保留默认平台的副本，兼容旧后台。编辑时不能因前端调整顺序而改变默认平台。
            $primary = $creating ? reset($platforms) : ($platforms[$app->platform] ?? null);
            if (!$primary) {
                throw new AdminException('缺少原默认平台，请刷新后重试');
            }
            $common = Arr::except($data, ['id', 'platforms', ...SystemAppPlatform::MIRROR_FIELDS]);
            if ($creating) {
                $common['markets'] ??= [];
            }
            $app->fill($common + $primary->only(SystemAppPlatform::MIRROR_FIELDS));
            $app->save();
            $rebuild = false;
            foreach ($platforms as $platform) {
                $rebuild = $rebuild || !$platform->exists || $platform->isDirty('package_name');
                $app->platforms()->save($platform);
            }
            if ($creating) {
                $this->createAgreementsFromMerchantTemplates($app);
                $this->createDefaultUserWhiteListFilter((int) $app->id);
            }
            DB::afterCommit(function () use ($app, $rebuild) {
                SystemAppPlatform::forgetCache($app->id);
                if ($rebuild) {
                    AppPackageMap::rebuild();
                }
            });

            return $app;
        });

        return $creating ? $app : 1;
    }

    /**
     * 新建应用后按主体协议母版生成应用协议，并替换协议内容里的应用名称占位符。
     */
    private function createAgreementsFromMerchantTemplates($app): void
    {
        if (empty($app['mer_id'])) {
            return;
        }

        $merchant = Merchant::query()->find((int)$app['mer_id']);
        if (!$merchant || empty($merchant['agreement_templates'])) {
            return;
        }

        foreach ($merchant['agreement_templates'] as $template) {
            if (!is_array($template) || (int)($template['status'] ?? 1) !== 1) {
                continue;
            }
            if (empty($template['title']) || empty($template['type']) || empty($template['content'])) {
                continue;
            }

            $type = (string)$template['type'];
            $platform = (string)($template['platform'] ?? 'all');
            $version = 'all';
            $exists = AppAgreement::query()
                ->where('app_id', (int)$app['id'])
                ->where('type', $type)
                ->where('platform', $platform)
                ->where('version', $version)
                ->exists();
            if ($exists) {
                continue;
            }

            AppAgreement::query()->create([
                'app_id' => (int)$app['id'],
                'type' => $type,
                'platform' => $platform,
                'version' => $version,
                'title' => str_replace('{APP名称}', (string)$app['name'], (string)$template['title']),
                'content' => str_replace('{APP名称}', (string)$app['name'], (string)$template['content']),
                'remark' => (string)($template['remark'] ?? '由主体协议母版自动生成，创建应用时同步。'),
                'sort' => 0,
                'status' => 1,
            ]);
        }
    }

    private function createDefaultUserWhiteListFilter(int $appId): void
    {
        if ($appId <= 0) {
            return;
        }

        $exists = AppConfig::query()
            ->where('app_id', $appId)
            ->where('channel', 'all')
            ->where('key', AppConfig::USER_WHITE_LIST_FILTER_KEY)
            ->exists();
        if ($exists) {
            return;
        }

        AppConfig::query()->create(AppConfig::defaultUserWhiteListFilterAttributes($appId));
    }

    public function softDel($id, string $key = null): int
    {
        $result = $this->dao->softDel($id, $key);
        SystemAppPlatform::forgetCache($id);
        AppPackageMap::rebuild();

        return $result;
    }

    /**
     * 修改应用状态
     *
     * @param int $id
     * @param $is_enable
     * @return boolean
     * @throws AdminException
     */
    public function setShow(int $id, $is_enable): bool
    {
        $info = $this->dao->get($id);
        if (!$info) {
            throw new AdminException(400594);
        }

        DB::transaction(function () use ($id, $is_enable) {
            $app = SystemApp::query()->lockForUpdate()->findOrFail($id);
            if ($is_enable && !$app->platforms()->where('is_enable', 1)->exists()) {
                throw new AdminException('请先启用至少一个平台');
            }
            $app->update(['is_enable' => (int) $is_enable]);
        });
        SystemAppPlatform::forgetCache($id);

        return true;
    }

    public function getAppConfig(int $id): array
    {
        $configs = [];

        $appInfo = $this->dao->getRowByCache($id);
        if (!empty($appInfo)) {
            $platform = SystemAppPlatform::forClient($id, ClientRequestContext::packageName(), ClientRequestContext::platform());
            if ($platform) {
                $appInfo = array_replace($appInfo, Arr::only($platform, SystemAppPlatform::MIRROR_FIELDS));
                $appInfo['is_enable'] = (int) ($appInfo['is_enable'] && $platform['is_enable']);
            }
            $configFields = [
                'logo',
                'is_enable',
                'score_switch',
                'auto_transfer_switch',
                'contact_type',
                'contact_number',
                'contact_email',
                'subscribe_switch',
                'push_channel',
                'uPush_app_key',
                'uPush_app_secret',
                'jPush_app_key',
                'jPush_app_secret',
                'umeng_app_key',
                'ad_switch',
                'topon_app_id',
                'topon_app_key',
                'pangolin_app_id',
                'pangolin_app_key',
                'gromore_app_id',
                'gromore_app_key',
                'youlianghui_app_id',
                'youlianghui_app_key',
                'allowlist_switch',
                'allowlist_ad_channel',
                'splash_ad_code',
                'interstitial_ad_code',
                'native_ad_code',
                'banner_ad_code',
                'draw_ad_code',
            ];
            $configs = array_filter($appInfo, function ($key) use ($configFields) {
                return in_array($key, $configFields);
            }, ARRAY_FILTER_USE_KEY);
        }

        return $configs;
    }
}
