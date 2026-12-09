<?php

namespace App\Support\Services;

use App\Models\AppPayment;
use App\Exceptions\ApiException;
use Illuminate\Http\Client\ConnectionException;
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
        return self::exchangeCode($appId, $secret, $code)['openid'];
    }

    public static function exchangeCode(string $appId, string $secret, string $code): array
    {
        $appId = trim($appId);
        $secret = trim($secret);
        $code = trim($code);
        if ($appId === '' || $secret === '') {
            logger()->warning('微信小程序登录缺少 AppID 或 AppSecret', [
                'mini_app_id' => $appId,
                'has_secret' => $secret !== '',
            ]);
            throw new ApiException('小程序支付未配置 AppID 或 AppSecret');
        }
        if ($code === '') {
            logger()->warning('微信小程序登录缺少 code', ['mini_app_id' => $appId]);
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
        } catch (ConnectionException $e) {
            logger()->error('微信小程序登录失败', [
                'mini_app_id' => $appId,
            ]);

            throw new ApiException('微信登录失败，请稍后重试');
        }

        $body = $response->json();
        if (!is_array($body)) {
            logger()->error('微信小程序登录返回异常', [
                'mini_app_id' => $appId,
                'status' => $response->status(),
            ]);

            throw new ApiException('微信登录失败，请稍后重试');
        }

        $errcode = (int) ($body['errcode'] ?? 0);
        if (!$response->successful() || $errcode !== 0 || !is_string($body['openid'] ?? null) || $body['openid'] === '') {
            logger()->warning('微信小程序登录未返回 openid', [
                'mini_app_id' => $appId,
                'status' => $response->status(),
                'errcode' => $errcode,
                'errmsg' => $body['errmsg'] ?? '',
            ]);

            throw new ApiException(self::message($errcode));
        }

        return ['openid' => $body['openid'], 'session_key' => $body['session_key'] ?? null];
    }

    public static function accessToken(string $appId, string $secret): string
    {
        $appId = trim($appId);
        $secret = trim($secret);
        if ($appId === '' || $secret === '') {
            throw new ApiException('小程序未配置 AppID 或 AppSecret');
        }

        try {
            $token = Http::timeout(5)->acceptJson()->post('https://api.weixin.qq.com/cgi-bin/stable_token', [
                'grant_type' => 'client_credential',
                'appid' => $appId,
                'secret' => $secret,
            ]);
        } catch (ConnectionException $e) {
            throw new ApiException('连接微信失败，请稍后重试');
        }

        $tokenBody = $token->json();
        $accessToken = is_array($tokenBody) ? (string) ($tokenBody['access_token'] ?? '') : '';
        if (!$token->successful() || $accessToken === '') {
            logger()->warning('微信小程序凭证无效', self::wechatBodyContext('', $appId, $token->status(), $tokenBody));
            throw new ApiException('获取微信小程序凭证失败');
        }

        return $accessToken;
    }

    public static function urlLink(
        string $appId,
        string $secret,
        string $orderNo,
        string $envVersion = 'release',
        array $query = []
    ): string {
        $orderNo = trim($orderNo);
        $accessToken = self::accessToken($appId, $secret);

        try {
            $response = Http::timeout(5)->acceptJson()->post(
                'https://api.weixin.qq.com/wxa/generate_urllink?access_token=' . rawurlencode($accessToken),
                [
                    'path' => AppPayment::MiniPayPath,
                    'query' => http_build_query(['order_no' => $orderNo] + $query),
                    'env_version' => $envVersion,
                    'expire_type' => 1,
                    'expire_interval' => 1,
                ]
            );
        } catch (ConnectionException $e) {
            logger()->error('微信小程序链接请求失败', [
                'order_no' => $orderNo,
                'mini_app_id' => $appId,
                'path' => AppPayment::MiniPayPath,
            ]);
            throw new ApiException('连接微信失败，请稍后重试');
        }

        $body = $response->json();
        $link = is_array($body) ? ($body['url_link'] ?? null) : null;
        $errcode = is_array($body) ? (int) ($body['errcode'] ?? 0) : 0;
        if (!$response->successful() || $errcode !== 0 || !is_string($link) || !str_starts_with($link, 'https://')) {
            logger()->warning('微信小程序链接生成失败', self::wechatBodyContext($orderNo, $appId, $response->status(), $body) + [
                'path' => AppPayment::MiniPayPath,
            ]);
            throw new ApiException('微信小程序链接生成失败');
        }

        return $link;
    }

    private static function wechatBodyContext(string $orderNo, string $appId, int $status, mixed $body): array
    {
        return [
            'order_no' => $orderNo,
            'mini_app_id' => $appId,
            'status' => $status,
            'errcode' => is_array($body) ? ($body['errcode'] ?? '') : '',
            'errmsg' => is_array($body) ? ($body['errmsg'] ?? '') : '',
        ];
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
