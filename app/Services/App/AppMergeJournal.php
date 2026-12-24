<?php

namespace App\Services\App;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AppMergeJournal
{
    public function __construct(private int $batch)
    {
    }

    /** 仅保存本次修改字段的原值，并记录更新后的整行摘要。 */
    public function change(string $table, object $row, array $values): void
    {
        $before = array_intersect_key((array) $row, $values);
        if (count($before) !== count($values)) {
            throw new RuntimeException("缺少迁移字段 $table");
        }
        if (!array_diff_assoc($before, $values)) {
            return;
        }
        if (DB::table($table)->where('id', $row->id)->update($values) !== 1) {
            throw new RuntimeException("更新失败 $table #$row->id");
        }
        $this->record($table, $row->id, $before);
    }

    /** 加密保存超额时需移出的安卓档案，供批次回滚时恢复。 */
    public function archiveProfile(object $profile): void
    {
        DB::table('app_merge_changes')->insert([
            'batch_id' => $this->batch, 'table_name' => 'user_profile', 'record_id' => $profile->id,
            'before_encrypted' => Crypt::encrypt((array) $profile),
            'after_hash' => hash('sha256', serialize(null)),
        ]);
        if (DB::table('user_profile')->where('id', $profile->id)->delete() !== 1) {
            throw new RuntimeException("归档失败 #$profile->id");
        }
    }

    /** 登记合并期间新增的行，回滚时按记录删除。 */
    public function insert(string $table, array $values): void
    {
        $this->record($table, DB::table($table)->insertGetId($values), null);
    }

    private static function snapshot(string $table, ?object $row): string
    {
        // 兼容新增可空列前的批次，实际写入的平台仍纳入回滚校验。
        if ($table === 'member_orders' && $row && !isset($row->platform)) {
            $row = clone $row;
            unset($row->platform);
        }
        return serialize($row);
    }

    /** 将恢复所需的原值加密写入批次日志，避免明文保存密码等敏感字段。 */
    private function record(string $table, int $id, ?array $before): void
    {
        $current = DB::table($table)->find($id);
        DB::table('app_merge_changes')->insert([
            'batch_id' => $this->batch, 'table_name' => $table, 'record_id' => $id,
            'before_encrypted' => $before === null ? null : Crypt::encrypt($before),
            'after_hash' => hash('sha256', self::snapshot($table, $current)),
        ]);
    }

    /** 按变更的逆序核对记录。预览只检查，执行时才还原数据。 */
    public function restore(bool $execute): int
    {
        $count = 0;
        $changes = DB::table('app_merge_changes')->where('batch_id', $this->batch)->orderByDesc('id')->get();
        foreach ($changes as $change) {
            $row = DB::table($change->table_name)->where('id', $change->record_id);
            $current = $row->when($execute, fn ($q) => $q->lockForUpdate())->first();
            if (!hash_equals($change->after_hash, hash('sha256', self::snapshot($change->table_name, $current)))) {
                throw new RuntimeException("记录已变化，拒绝覆盖 {$change->table_name} #{$change->record_id}");
            }
            $before = $change->before_encrypted === null ? null : Crypt::decrypt($change->before_encrypted);
            if ($current === null) {
                if ($change->table_name !== 'user_profile' || ($before['id'] ?? null) != $change->record_id) {
                    throw new RuntimeException('档案恢复记录无效');
                }
                if ($execute) {
                    DB::table('user_profile')->insert($before);
                }
            } elseif ($execute) {
                $before === null ? $row->delete() : $row->update($before);
            }
            $count++;
        }
        return $count;
    }

    /** 覆盖新增、删除和未被迁移直接修改的主应用数据。开放写入后有差异就转人工恢复。 */
    public static function digest(int $source, int $target): string
    {
        $hash = hash_init('sha256');
        $ids = [$source, $target];
        $tables = array_merge(['system_apps', 'system_app_platforms', 'users', 'app_payments',
            'app_pay_contact_apps', 'app_version_plan_tasks'], array_keys(AppMergeService::RELATED));
        foreach ($tables as $table) {
            $query = DB::table($table);
            if ($table === 'system_apps') {
                $query->whereIn('id', $ids);
            } elseif ($table === 'app_version_plan_tasks') {
                $query->whereIn('plan_id', DB::table('app_version_plans')->select('id')->whereIn('app_id', $ids));
            } elseif (in_array($table, AppMergeService::USER_ONLY, true)) {
                $query->whereIn(AppMergeService::RELATED[$table], DB::table('users')->select('id')->whereIn('app_id', array_map('strval', $ids)));
            } else {
                $query->whereIn('app_id', $table === 'users' ? array_map('strval', $ids) : $ids);
            }
            hash_update($hash, $table);
            foreach ($query->orderBy('id')->cursor() as $row) {
                hash_update($hash, self::snapshot($table, $row));
            }
        }
        return hash_final($hash);
    }
}
