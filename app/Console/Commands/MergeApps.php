<?php

namespace App\Console\Commands;

use App\Services\App\AppMergePlan;
use App\Services\App\AppMergeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class MergeApps extends Command
{
    protected $signature = 'app:merge {source} {target} {--dry-run} {--execute}
        {--verify-all : 正式合并时将本批次全部同名账号按已核实处理，保留鸿蒙密码}
        {--export= : 新建待核实的 JSON 清单} {--review= : 已核实的 JSON 清单}';
    protected $description = '预检两对历史应用；正式合并使用 --review 或 --verify-all';

    public function handle(AppMergePlan $planner, AppMergeService $service): int
    {
        try {
            $source = (int) $this->argument('source');
            $target = (int) $this->argument('target');
            if ((string) $source !== (string) $this->argument('source') || (string) $target !== (string) $this->argument('target')) {
                throw new RuntimeException('请填写完整的数字应用 ID');
            }
            $verifyAll = $this->option('verify-all');
            $path = $this->option('review');
            if ($verifyAll && !$this->option('execute')) {
                throw new RuntimeException('--verify-all 仅可与 --execute 一起使用');
            }
            if ($this->option('execute')) {
                if ($this->option('dry-run') || $this->option('export') !== null) {
                    throw new RuntimeException('正式合并不能同时预览或导出');
                }
                if ($verifyAll === ($path !== null)) {
                    throw new RuntimeException('正式合并需在 --review 和 --verify-all 中选择一项');
                }
                if (!app()->isDownForMaintenance() && !app()->environment('local', 'testing')) {
                    throw new RuntimeException('需暂停业务写入及相关队列后再执行');
                }
                $review = [];
                if ($verifyAll) {
                    $this->warn('本批次全部同名账号将合并，保留安卓 UID 和鸿蒙密码。');
                } else {
                    if (!is_file($path) || !is_readable($path)) {
                        throw new RuntimeException('核实清单不可读');
                    }
                    $review = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                }
                $id = $service->execute($source, $target, $review, $verifyAll);
                $this->info("合并完成，批次 $id");
                return self::SUCCESS;
            }

            $plan = DB::transaction(fn () => $planner->inspect($source, $target));
            $this->table(array_keys($plan['summary']), [array_values($plan['summary'])]);
            $this->line('预览模式，未写入数据库。合并同名账号时保留安卓 UID 和鸿蒙密码。');
            foreach ($plan['issues'] as $issue) {
                $this->error($issue);
            }
            if ($file = $this->option('export')) {
                if (str_contains($file, '://')) {
                    throw new RuntimeException('清单仅允许写入本地文件');
                }
                $json = json_encode($plan['conflicts'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                $mask = umask(0077);
                try {
                    $out = @fopen($file, 'xb');
                    if (!$out || fwrite($out, $json) !== strlen($json)) {
                        throw new RuntimeException('无法新建清单，请使用未占用的路径');
                    }
                    fclose($out);
                } finally {
                    umask($mask);
                }
            }
            return $plan['issues'] ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(get_class($e) === RuntimeException::class ? $e->getMessage() : '预检或合并失败，请核对数据结构和核实清单。');
            return self::FAILURE;
        }
    }
}
