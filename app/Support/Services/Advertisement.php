<?php

namespace App\Support\Services;

use App\Models\AppAdvertisement;
use App\Models\SystemApp;

class Advertisement
{
    public static function cacheByAppId($appId): array
    {
        $cacheKey = sprintf(AppAdvertisement::CACHE_BY_APPID, $appId);

        $configs = AppAdvertisement::query()->where('app_id', $appId)
            ->where('status', 1)
            ->get(['title', 'market_channel', 'position', 'type', 'channels'])
            ->toArray();
        cache()->put($cacheKey, $configs, now()->addMonth());

        return $configs;
    }

    public static function getAdvertisementsByAppId($appId)
    {
        $cacheKey = sprintf(AppAdvertisement::CACHE_BY_APPID, $appId);

        $configs = cache($cacheKey);
        if ($configs === null) {
            $configs = AppAdvertisement::query()->where('app_id', $appId)
                ->where('status', 1)
                ->orderBy('id', 'desc')
                ->get(['title', 'market_channel', 'position', 'type', 'channels'])
                ->toArray();
            cache()->put($cacheKey, $configs, now()->addMonth());
        }

        return $configs;
    }

    public static function getAdvertisementsByAppIdChannel($appId, $channel): array
    {
        $configs = self::getAdvertisementsByAppId($appId);
        if (empty($configs)) {
            return [];
        }

        $channel = (string)$channel;
        $aliases = SystemApp::marketChannelAliases($channel);
        $data = [];
        foreach (collect($configs)->groupBy('type') as $items) {
            $single = $shared = $all = null;
            foreach ($items as $item) {
                $markets = (string)$item['market_channel'];
                if ($markets === $channel && !str_contains($markets, ',')) {
                    $single = $item;
                } elseif ($markets === 'all') {
                    $all ??= $item;
                } elseif (array_intersect($aliases, AppAdvertisement::marketChannelList($markets))) {
                    $shared = array_replace($item, ['market_channel' => $channel]);
                }
            }

            // 单渠道精确匹配优先，其次匹配共用渠道或别名，最后使用全部渠道。
            $config = $single ?? $shared ?? $all;
            if ($config !== null) {
                $data[] = $config;
            }
        }

        return $data;
    }

}
