<?php

namespace App\Services\Statistics;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class GroMoreOpenApiClient
{
    public const DAILY_PATH = '/union_media/open/api/mediation/get_daily_income_report_data';
    public const HOURLY_PATH = '/union_media/open/api/v1/mediation/get_hour_report_data';

    public function sign(array $params, string $securityKey): string
    {
        unset($params['sign']);
        $params = array_filter($params, static fn ($value) => $value !== '' && $value !== null);
        ksort($params);

        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return md5(implode('&', $pairs) . $securityKey);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function dailyReport(array $params): array
    {
        return $this->paginate(self::DAILY_PATH, $params, 'report_list', true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function hourlyReport(array $params): array
    {
        return $this->paginate(self::HOURLY_PATH, $params, 'reportlist', false);
    }

    public function configured(): bool
    {
        return $this->userId() !== '' && $this->roleId() !== '' && $this->securityKey() !== '';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function paginate(string $path, array $params, string $listKey, bool $daily): array
    {
        $this->assertConfigured();

        $limit = max(1, min(5000, (int) config('gromore.page_size', 500)));
        $offset = 0;
        $rows = [];

        for ($page = 0; $page < 50; $page++) {
            $query = $params + [
                'user_id' => $this->userId(),
                'role_id' => $this->roleId(),
                'sign_type' => 'MD5',
                'version' => '2.0',
                'offset' => $offset,
                'limit' => $limit,
            ];
            if ($daily) {
                $query['timestamp'] = time();
            } else {
                $query['current_time'] = now()->format('Y-m-d H:i:s');
            }
            $query['sign'] = $this->sign($query, $this->securityKey());

            $payload = $this->request($path, $query);
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $list = $data[$listKey] ?? [];
            if (!is_array($list)) {
                $list = [];
            }
            foreach ($list as $item) {
                if (is_array($item)) {
                    $rows[] = $item;
                }
            }

            if ($daily) {
                if ((int) ($data['has_next'] ?? 0) !== 1) {
                    break;
                }
            } else {
                $total = (int) ($data['total'] ?? count($rows));
                if (count($rows) >= $total || $list === []) {
                    break;
                }
            }

            $offset += $limit;
        }

        return $rows;
    }

    private function request(string $path, array $query): array
    {
        $host = rtrim((string) config('gromore.host'), '/');
        try {
            $response = Http::timeout((int) config('gromore.timeout', 20))
                ->acceptJson()
                ->get($host . $path, $query);
        } catch (\Throwable $exception) {
            throw new RuntimeException('GroMore 请求失败：' . $exception->getMessage(), 0, $exception);
        }

        $body = $response->json();
        if (!is_array($body)) {
            throw new RuntimeException('GroMore 返回无法解析，HTTP ' . $response->status());
        }

        $code = (string) ($body['code'] ?? '');
        if ($code !== '100') {
            $message = trim((string) ($body['message'] ?? ''));
            throw new RuntimeException('GroMore 返回 ' . $code . ($message !== '' ? ' ' . $message : ''));
        }

        return $body;
    }

    private function assertConfigured(): void
    {
        if (!$this->configured()) {
            throw new RuntimeException('未配置 GroMore 报表 User ID、Role ID 或 Security Key');
        }
    }

    private function userId(): string
    {
        return trim((string) config('gromore.user_id'));
    }

    private function roleId(): string
    {
        return trim((string) config('gromore.role_id'));
    }

    private function securityKey(): string
    {
        return (string) config('gromore.security_key');
    }
}
