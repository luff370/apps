<?php

namespace App\Support\Utils;

use App\Models\User;
use App\Exceptions\AuthException;
use App\Support\Services\ClientRequestContext;

class Token
{
    // token缓存时长（30天）
    const ttl = 3600 * 24 * 30;

    // token续期剩余时间
    const renewal = 3600 * 24 * 10;

    private static function cacheKey(string $token): string
    {
        return 'api-token:' . $token;
    }

    public static function generate(array $params, $token = ''): string
    {
        $params['ita'] = time();
        $params['exp'] = time() + self::ttl;

        $params = json_encode($params);
        if (empty($token)) {
            $token = md5($params);
        }
        cache()->put(self::cacheKey($token), $params, self::ttl);

        return $token;
    }

    /**
     * 只读缓存里的用户 ID。缓存不存在时返回 0，不续期、不按 uuid 重建 token。
     */
    public static function cachedUserId(?string $token): int
    {
        if ($token === null || $token === '') {
            return 0;
        }

        $jsonData = cache(self::cacheKey($token));
        if (empty($jsonData)) {
            return 0;
        }

        $data = json_decode($jsonData, true);

        return (int) ($data['user_id'] ?? 0);
    }

    /**
     * @throws \App\Exceptions\AuthException
     */
    public static function verify($token)
    {
        $jsonData = cache(self::cacheKey($token));
        if (empty($jsonData)) {
            $uuid = ClientRequestContext::uuid();
            if (!empty($uuid)) {
                $user = User::query()->select(['id', 'is_reg'])->where('uuid', $uuid)->where('is_del', 0)->first();
                if (!empty($user)) {
                    self::generate(['user_id' => $user['id'], 'login_way' => 'account', 'is_reg' => $user['is_reg']], $token);
                    $jsonData = cache(self::cacheKey($token));
                }
            }
        }

        if (empty($jsonData)) {
            throw new AuthException('登录失效，请重新登录');
        }

        $data = json_decode($jsonData, true);
        if (empty($data) || empty($data['user_id'])) {
            throw new AuthException('登录失效，Token解析失败');
        }

        $userId = (int) $data['user_id'];
        $revokedAt = (int) cache(self::revokeKey($userId));
        // 后台注销会记下作废时间。不删缓存里的 token，避免缓存空了之后按 uuid 把会话又建回来。
        if ($revokedAt > 0 && (int) ($data['ita'] ?? 0) <= $revokedAt) {
            throw new AuthException('登录失效，请重新登录');
        }

        // token续期
        if (!empty($data['exp']) && $data['exp'] - time() < self::renewal) {
            $data['exp'] = time() + self::ttl;
            cache()->put(self::cacheKey($token), json_encode($data), self::ttl);
        }

        return $data;
    }

    /**
     * 作废该用户已经签发的登录态。之后新登录得到的 token 仍然有效。
     */
    public static function revokeUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        // 现存 token 最长还能再活一个 ttl，作废标记要比它更晚过期，避免旧 token 恢复可用。
        cache()->put(self::revokeKey($userId), time(), self::ttl);
    }

    private static function revokeKey(int $userId): string
    {
        return 'api-token-revoke:' . $userId;
    }

    /**
     * 用户注销
     *
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public static function signOut(): bool
    {
        $token = ClientRequestContext::token();
        if ($token) {
            cache()->delete(self::cacheKey($token));
        }

        return true;
    }
}
