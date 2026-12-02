<?php

namespace App\Support\Services;

use App\Exceptions\ApiException;
use Illuminate\Support\Facades\Http;

class WechatMiniSession
{
    /**
     * 用小程序 wx.login 的 code 换 openid。
     *
     * @throws ApiException
     */
    public static function openid(string $appId, string $secret, string $code): string
    {
        $appId = trim($appId);
        $secret = trim($secret);
        $code = trim($code);
        if ($appId === '' || $secret === '') {
            throw new ApiException('小程序支付未配置 AppID 或 AppSecret');
        }
        if ($code === '') {
            throw new ApiException('请提供小程序登录 code');
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->get('https://api.weixin.qq.com/sns/jscode2session', [
                    'appid' => $appId,
                    'secret' => $secret,
                    'js_code' => $code,
                    'grant_type' => 'authorization_code',
                ]);
        } catch (\Throwable $e) {
            logger()->error('微信小程序登录失败', [
                'mini_app_id' => $appId,
                'message' => $e->getMessage(),
            ]);

            throw new ApiException('微信登录失败，请稍后重试');
        }

        $body = $response->json();
        if (!is_array($body)) {
            logger()->error('微信小程序登录返回异常', [
                'mini_app_id' => $appId,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new ApiException('微信登录失败，请稍后重试');
        }

        $errcode = (int) ($body['errcode'] ?? 0);
        if ($errcode !== 0 || empty($body['openid'])) {
            logger()->warning('微信小程序登录未返回 openid', [
                'mini_app_id' => $appId,
                'status' => $response->status(),
                'errcode' => $errcode,
                'errmsg' => $body['errmsg'] ?? '',
            ]);

            throw new ApiException(self::message($errcode));
        }

        return (string) $body['openid'];
    }

    private static function message(int $errcode): string
    {
        return match ($errcode) {
            40029, 40163 => '登录 code 无效或已使用，请重新进入小程序',
            45011 => '微信登录过于频繁，请稍后再试',
            default => '微信登录失败，请稍后重试',
        };
    }
}
