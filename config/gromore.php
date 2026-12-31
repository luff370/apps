<?php

return [
    'host' => env('GROMORE_HOST', 'https://www.csjplatform.com'),
    'user_id' => env('GROMORE_USER_ID', ''),
    'role_id' => env('GROMORE_ROLE_ID', ''),
    'security_key' => env('GROMORE_SECURITY_KEY', ''),
    'timeout' => (int) env('GROMORE_TIMEOUT', 20),
    'page_size' => (int) env('GROMORE_PAGE_SIZE', 500),
];
