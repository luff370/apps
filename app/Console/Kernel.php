<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // 每分钟执行用户统计定时任务
        $schedule->command('app:user-statistics')->everyFiveMinutes();

        // 友盟日统计有延迟，每小时补拉昨天和今天
        $schedule->command('umeng:sync-stats')->hourly()->withoutOverlapping(50);

        // GroMore 当日走小时级预估，历史走天级日报，并回补最近两天
        $schedule->command('gromore:sync-revenue')->hourly()->withoutOverlapping(50);

        // 每天 8:00 12:00 21:00 执行违章举报内容审核操作
        $schedule->command('app:traffic-audit-successful')->dailyAt('08:00');
        $schedule->command('app:traffic-audit-failed')->dailyAt('08:30');
        $schedule->command('app:traffic-audit-failed')->dailyAt('12:00');
        $schedule->command('app:traffic-audit-failed')->dailyAt('21:00');

        // 每天1:30执行违章举报图片删除操作
        $schedule->command('app:traffic-images-delete')->dailyAt('01:30');

        // 凌晨分批清理过期探针，单次限时，不和白天的写入抢锁
        $schedule->command('app:risk-probe-logs-prune')->dailyAt('03:00')->withoutOverlapping(70);
        $schedule->command('app:risk-ledger-sync --batch=200 --max-seconds=10')->everyMinute()->withoutOverlapping(3);
        $schedule->command('app:risk-activity-sync')->everyMinute()->withoutOverlapping(3);
        $schedule->command('app:risk-auto-release')->everyFiveMinutes()->withoutOverlapping(8);

        // 每天6:00-24:00 每两小时执行违章举报内容重新排序操作
        $schedule->command('app:traffic-violation-generate-sort')->between('06:00', '00:00')->everyTwoHours();

        // 每天6:00-24:00 每两10分钟执行文章内容重新排序操作
        // $schedule->command('app:article-generate-showtime')->between('06:00', '00:00')->everyTenMinutes();

        // 每天10点执行自动转账定时任务
        $schedule->command('app:user-withdrawal-auto-transfer')->dailyAt('10:00');

        // 每天1:00执行订阅用户状态检测定时任务
        $schedule->command('subscriptions:check')->dailyAt('01:00');
        // 支付宝续费只能在 7:00 到 22:00 扣款，失败后在当天再试两次。
        $schedule->command('alipay:agreement-renew')->dailyAt('10:00');
        $schedule->command('alipay:agreement-renew')->dailyAt('16:00');
        $schedule->command('alipay:agreement-renew')->dailyAt('20:00');
        $schedule->command('wechat-virtual-pay:reconcile')->everyMinute()->withoutOverlapping(2);

        // 每天00:00执行用户会员状态变更定时任务
        $schedule->command('app:member-status-auto-update')->dailyAt('00:00');

        // 会员过期满一个月后清理超量档案，保留最新非会员上限条数
        $schedule->command('app:user-archive-prune-expired')->dailyAt('00:20');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
