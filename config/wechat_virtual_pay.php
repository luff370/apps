<?php

return [
    'apps' => json_decode((string) env('WECHAT_VIRTUAL_PAY_APPS', '{}'), true, flags: JSON_THROW_ON_ERROR),
];
