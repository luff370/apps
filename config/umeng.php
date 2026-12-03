<?php

return [
    'api_key' => env('UMENG_OPENAPI_KEY', ''),
    'api_security' => env('UMENG_OPENAPI_SECURITY', ''),
    'gateway' => env('UMENG_OPENAPI_GATEWAY', 'https://gateway.open.umeng.com/openapi'),
    // 应用级接口每个 AppKey 每分钟 30 次，间隔 2 秒留出余量。
    'request_interval' => (float) env('UMENG_OPENAPI_INTERVAL', 2),

    // 友盟渠道标识 => 后台 market_channel。键用小写；中文名保持原样。
    'channel_aliases' => [
        'app store' => 'ios',
        'appstore' => 'ios',
        'app_store' => 'ios',
        'ios_appstore' => 'ios',
        'iphone' => 'ios',
        '苹果商店' => 'ios',
        'honor' => 'rongyao',
        '荣耀应用市场' => 'rongyao',
        'ohos' => 'hongmeng',
        'harmony' => 'hongmeng',
        'harmonyos' => 'hongmeng',
        '鸿蒙应用市场' => 'hongmeng',
        '华为应用市场' => 'huawei',
        '华为商店' => 'huawei',
        '小米应用商店' => 'xiaomi',
        '小米商店' => 'xiaomi',
        '应用宝' => 'yingyongbao',
        '腾讯应用宝' => 'yingyongbao',
        'myapp' => 'yingyongbao',
        '百度手机助手' => 'baidu',
        '百度助手' => 'baidu',
        '360手机助手' => '360',
        '360助手' => '360',
        'pp助手' => 'pp',
        'uc助手' => 'uc',
        'google play' => 'google',
        'play' => 'google',
    ],
];
