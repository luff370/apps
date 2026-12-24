<?php

namespace App\Services\App;

use App\Models\SystemAppPlatform;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AppMergePlan
{
    /** 预检合并条件并生成同名账号核实清单。正式执行时加锁重查，防止预检后数据变化。 */
    public function inspect(int $source, int $target, bool $lock = false): array
    {
        $map = config("app_legacy.mappings.$source");
        if (!$map || $target !== $map['app_id']) {
            throw new RuntimeException('只支持已登记的鸿蒙应用及对应主应用');
        }
        $apps = DB::table('system_apps')->whereIn('id', [$source, $target])->where('is_del', 0)
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        if (count($apps) !== 2 || $apps[$source]->package_name !== $map['package_name']
            || $apps[$source]->platform !== 'hongmeng' || $apps[$target]->platform !== 'android'
            || $apps[$target]->mer_id != $apps[$source]->mer_id) {
            throw new RuntimeException('应用已归档、平台、包名或主体不匹配');
        }
        foreach ($apps as $app) {
            $platform = DB::table('system_app_platforms')->where('app_id', $app->id)->get();
            if ($platform->count() !== 1) {
                throw new RuntimeException("应用 {$app->id} 需要一个原始平台");
            }
            foreach (SystemAppPlatform::MIRROR_FIELDS as $field) {
                if ($platform->first()->$field !== $app->$field) {
                    throw new RuntimeException("请先核对默认平台 {$app->id} / $field");
                }
            }
        }

        $users = DB::table('users')->where('app_id', (string) $source)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        // 沿用登录查询的 MySQL 排序规则，包含仅大小写不同的账号。
        $matches = DB::table('users as h')->join('users as a', 'h.account', '=', 'a.account')
            ->where('h.app_id', (string) $source)->where('a.app_id', (string) $target)
            ->where('h.account', '<>', '')->select('h.id as source_id', 'a.id as target_id')
            ->orderBy('h.id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $pairs = $matches->pluck('target_id', 'source_id')->all();
        if (count($pairs) !== $matches->count() || count(array_unique($pairs)) !== count($pairs)
            || DB::table('users')->where('app_id', (string) $source)->where('account', '<>', '')
                ->select('account')->groupBy('account')->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('同一登录名关联多个用户，需单独处理');
        }
        $targets = DB::table('users')->whereIn('id', array_values($pairs))->get()->keyBy('id');
        $counts = DB::table('user_profile')->whereIn('app_id', [$source, $target])
            ->whereIn('user_id', array_merge(array_keys($pairs), array_values($pairs)))
            ->groupBy('user_id')->selectRaw('user_id, count(*) as n')->pluck('n', 'user_id');
        $conflicts = [];
        $issues = [];
        foreach ($pairs as $from => $to) {
            $h = $users[$from];
            $a = $targets[$to];
            foreach ([$h, $a] as $user) {
                if (!$user->is_reg || $user->is_del || (string) $user->status !== '1' || !$user->password
                    || $user->balance != 0 || $user->integral != 0) {
                    $issues[] = "用户 {$user->id} 身份、余额或状态需要人工处理";
                }
            }
            $total = (int) ($counts[$from] ?? 0) + (int) ($counts[$to] ?? 0);
            $member = self::active($a) || self::active($h);
            $limit = max(1, (int) ($member ? config('user_archive.member_limit', 5000) : config('user_archive.guest_limit', 10)));
            $conflicts[] = [
                'source' => $from, 'target' => $to,
                'same_password' => hash_equals($a->password, $h->password),
                'same_spelling' => $a->account === $h->account,
                'archives' => $total,
                'harmony_archives' => (int) ($counts[$from] ?? 0),
                'archive_android_count' => $total > $limit ? (int) ($counts[$to] ?? 0) : 0,
                'active_members' => (int) self::active($a) + (int) self::active($h),
                'fingerprint' => hash_hmac('sha256', serialize([$source, $target, $h, $a, $counts[$from] ?? 0, $counts[$to] ?? 0]), config('app.key')),
                'verified' => false,
            ];
        }
        foreach (['users', 'user_uuids', 'user_profile'] as $table) {
            if (DB::table("$table as a")->join("$table as h", 'a.uuid', '=', 'h.uuid')
                ->where('a.app_id', (string) $target)->where('h.app_id', (string) $source)
                ->where('a.uuid', '<>', '')->exists()) {
                $issues[] = "$table 存在跨平台相同 UUID";
            }
        }
        foreach (['user_profile', 'member_orders', 'user_notice', 'user_feedback'] as $table) {
            if (DB::table("$table as h")->leftJoin('users as u', 'h.user_id', '=', 'u.id')
                ->where('h.app_id', $source)->where('h.user_id', '>', 0)
                ->where(fn ($q) => $q->whereNull('u.id')->orWhere('u.app_id', '<>', (string) $source))->exists()) {
                $issues[] = "$table 有无法匹配原用户的记录";
            }
        }
        foreach (DB::table('app_config')->where('app_id', $source)->where('channel', '<>', 'all')->get() as $config) {
            $current = DB::table('app_config')->where('app_id', $target)->where('channel', $config->channel)
                ->where('key', $config->key)->first();
            if ($current && ($current->value !== $config->value || $current->is_enable !== $config->is_enable
                || $current->version !== $config->version)) {
                $issues[] = "渠道配置冲突 {$config->channel}/{$config->key}";
            }
        }
        if (DB::table('subscription_orders')->whereIn('user_id', array_merge(array_keys($pairs), array_values($pairs)))->exists()) {
            $issues[] = '同名用户有订阅，需先核实续费归属';
        }
        $summary = ['用户' => $users->count(), '同名' => count($pairs),
            '密码不同' => count(array_filter($conflicts, fn ($r) => !$r['same_password'])),
            '超额归档安卓档案' => array_sum(array_column($conflicts, 'archive_android_count')),
            '未注销独立注册' => $users->reject(fn ($u) => isset($pairs[$u->id]) || !$u->is_reg || $u->is_del)->count(),
            '游客' => $users->filter(fn ($u) => !$u->is_reg && !$u->is_del)->count(),
            '有效会员' => $users->filter(fn ($u) => !$u->is_del && self::active($u))->count(),
            '档案' => DB::table('user_profile')->where('app_id', $source)->count(),
            '已支付订单' => DB::table('member_orders')->where('app_id', $source)->where('pay_status', 'paid')->count()];
        return compact('users', 'targets', 'pairs', 'conflicts', 'issues', 'summary');
    }

    /** 判断会员权益当前是否有效，永久会员不比较到期时间。 */
    public static function active(object $user): bool
    {
        return $user->is_vip && ((int) $user->vip_type === 2 || $user->overdue_time > time());
    }

    /** 计算同名账号合并后的权益。永久会员优先，两份有效付费时长核实后累计，其余取较晚到期日。 */
    public static function membership(object $a, object $h): array
    {
        $valid = array_values(array_filter([$a, $h], [self::class, 'active']));
        if (!$valid) {
            return ['is_vip' => 0];
        }
        $types = array_map(fn ($u) => (int) $u->vip_type, $valid);
        if (in_array(2, $types, true)) {
            return ['is_vip' => 1, 'vip_type' => 2, 'overdue_time' => 0, 'expires_date' => null];
        }
        $until = max(array_column($valid, 'overdue_time'));
        if ($types === [1, 1]) {
            // 只有核实为两个独立且未退款的付费权益才允许累计。
            foreach ($valid as $u) {
                if (!DB::table('member_orders')->where('user_id', $u->id)->where('pay_status', 'paid')
                    ->where('refund_status', 0)->where('is_subscribe', 0)->where('pay_price', '>', 0)->exists()) {
                    throw new RuntimeException("用户 {$u->id} 缺少可核对的付费订单");
                }
            }
            // 两份到期时间各包含一次当前时间，减去一次后仅叠加剩余时长。
            $until = $a->overdue_time + $h->overdue_time - time();
        }
        return ['is_vip' => 1, 'vip_type' => in_array(1, $types, true) ? 1 : $types[0],
            'overdue_time' => $until, 'expires_date' => date('Y-m-d H:i:s', $until)];
    }
}
