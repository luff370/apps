<?php

namespace App\Console\Commands;

use App\Services\Statistics\GroMoreRevenueSyncService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Throwable;

class SyncGroMoreRevenue extends Command
{
    protected $signature = 'gromore:sync-revenue {--start=} {--end=} {--app=}';

    protected $description = '从 GroMore 拉取广告收益并写入日报';

    public function handle(GroMoreRevenueSyncService $service): int
    {
        try {
            $end = $this->option('end')
                ? Carbon::parse((string) $this->option('end'))->startOfDay()
                : Carbon::today();
            $start = $this->option('start')
                ? Carbon::parse((string) $this->option('start'))->startOfDay()
                : $end->copy()->subDays(2);
        } catch (Throwable) {
            $this->error('日期格式需要是 Y-m-d');

            return self::FAILURE;
        }

        if ($start->gt($end)) {
            $this->error('开始日期不能晚于结束日期');

            return self::FAILURE;
        }

        $this->info('同步 GroMore 收益 ' . $start->toDateString() . ' 至 ' . $end->toDateString());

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

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
