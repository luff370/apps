<?php

namespace App\Services\Statistics;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class UmengOpenApiClient
{
    public function call(string $apiName, array $params = []): array
    {
        $attempt = 0;
        $last = null;
        while ($attempt < 3) {
            $attempt++;
            try {
                return $this->request($apiName, $params);
            } catch (RuntimeException $exception) {
                $last = $exception;
                if ($attempt >= 3 || !$this->throttled($exception->getMessage())) {
                    throw $exception;
                }
                $sleep = (int) config('umeng.rate_limit_sleep', 60);
                if ($sleep > 0) {
                    sleep($sleep);
                }
            }
        }

        throw $last ?? new RuntimeException($apiName . ' 请求失败');
    }

    public function sign(string $urlPath, array $params, string $security): string
    {
        $params = $this->stringify($params);
        ksort($params);
        $joined = '';
        foreach ($params as $key => $value) {
            $joined .= $key . $value;
        }

        return strtoupper(hash_hmac('sha1', $urlPath . $joined, $security));
    }

    private function request(string $apiName, array $params): array
    {
        $apiKey = trim((string) config('umeng.api_key'));
        $security = (string) config('umeng.api_security');
        if ($apiKey === '' || $security === '') {
            throw new RuntimeException('未配置友盟 OpenAPI 的 apiKey 或 apiSecurity');
        }

        $params = $this->stringify($params);
        $urlPath = "param2/1/com.umeng.uapp/{$apiName}/{$apiKey}";
        $params['_aop_signature'] = $this->sign($urlPath, $params, $security);
        $gateway = rtrim((string) config('umeng.gateway'), '/');
        $url = $gateway . '/' . $urlPath . '?' . http_build_query($params);

        try {
            $response = Http::timeout(20)->acceptJson()->get($url);
        } catch (\Throwable $exception) {
            throw new RuntimeException($apiName . ' 请求失败：' . $exception->getMessage(), 0, $exception);
        }

        $this->pause();
        $body = $response->json();
        if (!is_array($body)) {
            throw new RuntimeException($apiName . ' 返回无法解析，HTTP ' . $response->status());
        }
        if (!empty($body['error_code']) || !$response->successful()) {
            $message = (string) ($body['error_message'] ?? $body['error_code'] ?? ('HTTP ' . $response->status()));
            throw new RuntimeException($apiName . ' ' . $message);
        }

        return $body;
    }

    private function stringify(array $params): array
    {
        $normalized = [];
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $normalized[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $normalized;
    }

    private function throttled(string $message): bool
    {
        return str_contains($message, '流控')
            || str_contains($message, 'Limit')
            || str_contains($message, '403')
            || str_contains($message, 'Forbidden');
    }

    private function pause(): void
    {
        $seconds = (float) config('umeng.request_interval', 0);
        if ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
    }
}
