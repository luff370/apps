<?php

namespace App\Console\Commands;

use App\Services\Statistics\UmengStatsSyncService;
use Illuminate\Console\Command;
use Throwable;

class BindUmengApps extends Command
{
    protected $signature = 'umeng:bind-apps';

    protected $description = '按应用名称和平台，把友盟 AppKey 写入还没配置的后台应用';

    public function handle(UmengStatsSyncService $service): int
    {
        try {
            $result = $service->bindApps();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->report($result);

        return self::SUCCESS;
    }

    public function report(array $result): void
    {
        if ($result['bound'] === []) {
            $this->info('没有新的应用被自动对应');
        }
        foreach ($result['bound'] as $app) {
            $this->info("已对应 {$app['id']} {$app['name']} ← {$app['umeng_name']}（{$app['platform']}）");
        }
        foreach ($result['ambiguous'] as $app) {
            $locals = array_map(fn (array $local) => $local['id'] . ' ' . $local['name'], $app['local']);
            $this->warn("未自动对应 {$app['umeng_name']}（{$app['platform']}），本地有多个或已有其他 Key：" . implode('、', $locals));
        }
        foreach ($result['unmatched'] as $app) {
            $this->warn("友盟应用「{$app['umeng_name']}」（{$app['platform']}）在后台没有同名同平台的应用");
        }
    }
}
