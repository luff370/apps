<?php

namespace App\Console\Commands;

use App\Services\Statistics\UmengStatsSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class SyncUmengStats extends Command
{
    protected $signature = 'umeng:sync-stats {--start=} {--end=} {--app=}';

    protected $description = '从友盟 OpenAPI 拉取新增和活跃日统计';

    public function handle(UmengStatsSyncService $service): int
    {
        try {
            $end = $this->option('end')
                ? Carbon::parse((string) $this->option('end'))->startOfDay()
                : Carbon::today();
            $start = $this->option('start')
                ? Carbon::parse((string) $this->option('start'))->startOfDay()
                : $end->copy()->subDay();
        } catch (Throwable) {
            $this->error('日期格式需要是 Y-m-d');

            return self::FAILURE;
        }

        if ($start->gt($end)) {
            $this->error('开始日期不能晚于结束日期');

            return self::FAILURE;
        }

        $this->info('同步友盟统计 ' . $start->toDateString() . ' 至 ' . $end->toDateString());
        if ($this->call('umeng:bind-apps') !== self::SUCCESS) {
            $this->warn('自动对应友盟应用未完成，继续同步已配置的应用');
        }

        try {
            $result = $service->sync($start, $end, (int) $this->option('app'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($result['errors'] as $appId => $message) {
            $this->error("应用 {$appId} {$message}");
        }
        foreach ($result['warnings'] as $message) {
            $this->warn($message);
        }
        $this->info("完成：{$result['apps']} 个应用，写入 {$result['rows']} 行");
        if ($result['apps'] === 0) {
            $this->warn('没有应用配置了友盟统计 Key，未向友盟发起请求');
        }

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
