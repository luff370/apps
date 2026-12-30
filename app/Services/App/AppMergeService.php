<?php

namespace App\Services\App;

use App\Models\AppConfig;
use App\Models\SystemAppPlatform;
use App\Services\User\UserWhitelistService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AppMergeService
{
    public const USER_ONLY = ['device_tokens', 'favorites', 'user_third', 'renewal_preferences', 'user_money'];
    public const RELATED = [
        'user_profile' => 'user_id', 'member_orders' => 'user_id', 'subscription_orders' => 'user_id',
        'user_notice' => 'user_id', 'user_feedback' => 'user_id', 'user_deletion_requests' => 'user_id',
        'user_amount_change_log' => 'user_id', 'user_withdrawal' => 'user_id', 'transfer_orders' => 'user_id',
        'capital_flow' => 'uid', 'user_bill' => 'uid', 'device_tokens' => 'user_id', 'favorites' => 'user_id',
        'user_third' => 'user_id', 'renewal_preferences' => 'user_id', 'user_money' => 'uid',
        'user_uuids' => null, 'user_whitelist' => null, 'member_products' => null,
        'app_config' => null, 'app_agreements' => null, 'app_version_plans' => null, 'app_versions' => null,
        'app_advertisement' => null, 'system_config' => null, 'system_config_tab' => null,
    ];

    public function __construct(private AppMergePlan $planner)
    {
    }

    /** 在一个事务内合并一对应用。提交后旧客户端才切换到主应用，返回用于回滚的批次号。 */
    public function execute(int $source, int $target, array $review, bool $verifyAll = false): int
    {
        return DB::transaction(function () use ($source, $target, $review, $verifyAll) {
            $plan = $this->planner->inspect($source, $target, true);
            if ($plan['issues']) {
                throw new RuntimeException(implode('；', $plan['issues']));
            }
            // 批量确认只使用本次事务锁定的同名记录，仍保留上面的所有预检。
            if ($verifyAll) {
                $review = array_map(fn ($pair) => ['verified' => true] + $pair, $plan['conflicts']);
            }
            // 锁定数据后重新核对清单，防止预检后账号归属或需归档的档案数量发生变化。
            $verified = collect($review)->keyBy('source');
            if (count($review) !== count($plan['conflicts']) || $verified->count() !== count($review)) {
                throw new RuntimeException('同名账号清单数量变化或未提供核实记录');
            }
            foreach ($plan['conflicts'] as $pair) {
                $record = $verified->get($pair['source']);
                if (($record['verified'] ?? false) !== true || ($record['target'] ?? null) !== $pair['target']
                    || ($record['archive_android_count'] ?? null) !== $pair['archive_android_count']
                    || ($record['fingerprint'] ?? null) !== $pair['fingerprint']) {
                    throw new RuntimeException("用户 {$pair['source']} 尚未核实或数据发生变化");
                }
            }
            $batch = DB::table('app_merge_batches')->insertGetId([
                'source_app_id' => $source, 'target_app_id' => $target, 'state' => 'applying',
                'before_digest' => AppMergeJournal::digest($source, $target),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $journal = new AppMergeJournal($batch);
            $this->moveUsers($plan, $journal, $batch, $source, $target);
            $this->moveRelated($plan['pairs'], $journal, $source, $target);
            $this->movePlatform($journal, $source, $target);
            DB::table('app_merge_batches')->where('id', $batch)->update([
                'state' => 'active', 'digest' => AppMergeJournal::digest($source, $target), 'updated_at' => now(),
            ]);
            $this->invalidate($source, $target);
            return $batch;
        });
    }

    /** 迁移鸿蒙用户，按核实清单合并同名账号并记录新旧 UID 对应关系。 */
    private function moveUsers(array $plan, AppMergeJournal $journal, int $batch, int $source, int $target): void
    {
        $reviews = collect($plan['conflicts'])->keyBy('source');
        foreach ($plan['users'] as $user) {
            $to = $plan['pairs'][$user->id] ?? $user->id;
            DB::table('app_merge_users')->insert([
                'batch_id' => $batch, 'source_user_id' => $user->id, 'target_user_id' => $to,
            ]);
            // 游客和无同名冲突的用户保留原 UID。同名账号保留鸿蒙 UID 和鸿蒙密码，原登录态继续可用。
            if ($to === $user->id) {
                $journal->change('users', $user, ['app_id' => (string) $target]);
                continue;
            }
            $retired = $plan['targets'][$to];
            $archiveCount = $reviews->get($user->id)['archive_android_count'];
            if ($archiveCount > 0) {
                // 超额时先把原安卓档案存入可恢复的日志，鸿蒙档案留在保留账号上。
                $rows = DB::table('user_profile')->where('app_id', $target)->where('user_id', $to)
                    ->orderBy('id')->lockForUpdate()->get();
                if ($rows->count() !== $archiveCount) {
                    throw new RuntimeException("用户 $to 的档案数量已变化，请重新预检");
                }
                foreach ($rows as $row) {
                    $journal->archiveProfile($row);
                }
            }
            // 鸿蒙用户改挂主应用并合并权益，密码和 UID 不变。冲突的安卓用户移出主应用并停用，避免同名登录命中旧账号。
            $journal->change('users', $user, ['app_id' => (string) $target] + AppMergePlan::membership($retired, $user));
            $journal->change('users', $retired, [
                'app_id' => (string) $source, 'is_del' => 1, 'status' => '0', 'token' => '', 'is_vip' => 0,
            ]);
        }
    }

    /** 按用户映射迁移档案、订单等关联数据，兼容只有用户 ID 的表。 */
    private function moveRelated(array $pairs, AppMergeJournal $journal, int $source, int $target): void
    {
        // 同名账号保留鸿蒙 UID，关联数据从安卓 UID 改挂到鸿蒙 UID。
        $retired = array_flip($pairs);
        foreach (self::RELATED as $table => $uid) {
            $userOnly = in_array($table, self::USER_ONLY, true);
            $query = DB::table($table);
            if ($userOnly) {
                $query->whereIn($uid, array_keys($retired));
            } else {
                $query->where('app_id', $source);
                if ($uid) {
                    $query->orWhere(fn ($q) => $q->where('app_id', $target)->whereIn($uid, array_keys($retired)));
                }
            }
            foreach ($query->lockForUpdate()->orderBy('id')->get() as $row) {
                $values = $userOnly ? [] : ['app_id' => $target];
                if ($uid && isset($retired[$row->$uid])) {
                    $values[$uid] = $retired[$row->$uid];
                }
                // 旧鸿蒙 app/info 仍读取原 ID 下的默认值，只有具体渠道的配置随业务迁移。
                if (in_array($table, ['system_config', 'system_config_tab'], true)
                    || ($table === 'app_config' && $row->channel === 'all')) {
                    continue;
                }
                // 保留下单来源供追溯。实际付款可以切换平台，不能用这些字段限制支付或回调。
                if ($table === 'member_orders') {
                    $values['platform'] = (int) $row->app_id === $source ? 'hongmeng' : 'android';
                    $values['source_app_id'] = $row->source_app_id ?? $row->app_id;
                }
                if ($table === 'user_whitelist' && in_array($row->platform, ['', 'all', null], true)) {
                    $values['platform'] = 'hongmeng';
                }
                if ($table === 'member_products' && $row->platform === 'all') {
                    $values['platform'] = 'hongmeng';
                }
                if ($table === 'app_agreements' && $row->platform === 'all') {
                    $values['platform'] = 'hongmeng';
                }
                if ($table === 'app_config') {
                    $duplicate = DB::table($table)->where('app_id', $target)->where('channel', $row->channel)
                        ->where('key', $row->key)->first();
                    if ($duplicate) {
                        if ($duplicate->value !== $row->value || $duplicate->is_enable !== $row->is_enable
                            || $duplicate->version !== $row->version) {
                            throw new RuntimeException("渠道配置冲突 {$row->channel}/{$row->key}");
                        }
                        continue; // 相同配置只保留主应用生效，旧行随旧应用归档。
                    }
                }
                $journal->change($table, $row, $values);
            }
        }
    }

    /** 将鸿蒙包名、支付通道和微信联系人归到主应用，并归档旧应用入口。 */
    private function movePlatform(AppMergeJournal $journal, int $source, int $target): void
    {
        // 旧应用内的「全部」只能覆盖原平台，不能扩大到另一个应用。
        foreach (DB::table('user_whitelist')->where('app_id', $target)
            ->where(fn ($q) => $q->whereIn('platform', ['all', ''])->orWhereNull('platform'))
            ->lockForUpdate()->get() as $rule) {
            $journal->change('user_whitelist', $rule, ['platform' => 'android']);
        }
        $platform = DB::table('system_app_platforms')->where('app_id', $source)->lockForUpdate()->first();
        $journal->change('system_app_platforms', $platform, ['app_id' => $target]);
        // 只变更归属和平台，保留支付配置主键，确保历史订单的通知地址仍能找到原商户。
        foreach (DB::table('app_payments')->whereIn('app_id', [$source, $target])->lockForUpdate()->get() as $payment) {
            $journal->change('app_payments', $payment, [
                'app_id' => $target, 'platform' => (int) $payment->app_id === $source ? 'hongmeng' : 'android',
            ]);
        }
        foreach (DB::table('app_pay_contact_apps')->where('app_id', $source)->lockForUpdate()->get() as $contact) {
            if (!DB::table('app_pay_contact_apps')->where('app_id', $target)->where('contact_id', $contact->contact_id)->exists()) {
                $journal->change('app_pay_contact_apps', $contact, ['app_id' => $target]);
            }
        }
        // 混淆配置及别名保留原应用 ID 和原包名。
        $journal->change('system_apps', DB::table('system_apps')->find($source), ['is_del' => 1]);
    }

    /** 预览或恢复指定批次。合并后存在业务变更时停止，避免覆盖新订单和档案。 */
    public function rollback(int $batch, bool $execute): int
    {
        return DB::transaction(function () use ($batch, $execute) {
            $row = DB::table('app_merge_batches')->where('id', $batch)->where('state', 'active')
                ->when($execute, fn ($q) => $q->lockForUpdate())->first();
            if (!$row) {
                throw new RuntimeException('批次不存在或已回滚');
            }
            $source = $row->source_app_id;
            $target = $row->target_app_id;
            // 逐行恢复无法发现合并后新增的订单和档案，先校验整个批次涉及的数据，避免覆盖增量。
            if (!hash_equals($row->digest, AppMergeJournal::digest($source, $target))) {
                throw new RuntimeException('合并后已有新增或修改，停止自动回滚。请单独核对增量，避免覆盖订单和档案。');
            }
            $count = (new AppMergeJournal($batch))->restore($execute);
            if ($execute) {
                if (!$row->before_digest || !hash_equals($row->before_digest, AppMergeJournal::digest($source, $target))) {
                    throw new RuntimeException('恢复后数据与合并前不一致，已取消本次恢复');
                }
                DB::table('app_merge_batches')->where('id', $batch)->update(['state' => 'rolled_back', 'updated_at' => now()]);
                $this->invalidate($source, $target);
            }
            return $count;
        });
    }

    /** 事务提交后刷新两端的应用配置和白名单缓存。 */
    private function invalidate(int $source, int $target): void
    {
        // 缓存刷新失败时数据库已提交。先核对批次状态，再单独刷新缓存，避免重复合并。
        DB::afterCommit(function () use ($source, $target) {
            foreach ([$source, $target] as $id) {
                SystemAppPlatform::forgetCache($id);
                cache()->forget(sprintf(AppConfig::CACHE_BY_APPID, $id));
            }
            if (!app()->environment('local', 'testing')) {
                UserWhitelistService::cacheForIp();
                UserWhitelistService::cacheForDevice();
                UserWhitelistService::cacheForRegion();
            }
        });
    }
}
