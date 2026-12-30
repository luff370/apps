<?php

namespace App\Console\Commands;

use App\Services\App\AppMergeService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class RollbackAppMerge extends Command
{
    protected $signature = 'app:merge-rollback {batch} {--dry-run} {--execute}';
    protected $description = '按批次核对并恢复，发现后续业务写入则停止';

    public function handle(AppMergeService $service): int
    {
        try {
            $execute = $this->option('execute');
            $batch = (int) $this->argument('batch');
            if ((string) $batch !== (string) $this->argument('batch') || $batch <= 0 || ($execute && $this->option('dry-run'))) {
                throw new RuntimeException('批次或执行参数无效');
            }
            if ($execute && !app()->isDownForMaintenance() && !app()->environment('local', 'testing')) {
                throw new RuntimeException('需暂停业务写入及相关队列后再恢复');
            }
            $count = $service->rollback($batch, $execute);
            $this->info(($execute ? '已恢复' : '预览可恢复') . " $count 条记录");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error(get_class($e) === RuntimeException::class ? $e->getMessage() : '无法安全恢复，请核对快照及加密密钥。');
            return self::FAILURE;
        }
    }
}
