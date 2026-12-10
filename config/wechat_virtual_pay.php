<?php

$apps = json_decode((string) env('WECHAT_VIRTUAL_PAY_APPS', '{}'), true, flags: JSON_THROW_ON_ERROR) ?? [];
$appId = env('VIRTUAL_LOCAL_APP_ID');

if ($appId) {
    $credentials = [
        'mini_app_id' => env('VIRTUAL_MINI_APP_ID'),
        'mini_app_secret' => env('VIRTUAL_MINI_APP_SECRET'),
        'offer_id' => env('VIRTUAL_OFFER_ID'),
        'app_key' => env('VIRTUAL_APP_KEY'),
        'sandbox_app_key' => env('VIRTUAL_SANDBOX_APP_KEY'),
        'push_token' => env('VIRTUAL_PUSH_TOKEN'),
        'push_aes_key' => env('VIRTUAL_PUSH_AES_KEY'),
        'support_version' => env('VIRTUAL_SUPPORT_VERSION'),
        'env' => env('VIRTUAL_ENV'),
    ];
    $apps[$appId] = array_filter($credentials, fn ($value) => $value !== null && $value !== '') + ($apps[$appId] ?? []);
}

return ['apps' => $apps];
