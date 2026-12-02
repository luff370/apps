<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Support\Services\WechatMiniSession;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WechatMiniSessionTest extends TestCase
{
    public function test_it_exchanges_a_login_code_for_openid(): void
    {
        Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => Http::response([
                'openid' => 'oABC',
                'session_key' => 'secret-session',
            ]),
        ]);

        $openid = WechatMiniSession::openid('wx123', 'app-secret', 'login-code');

        $this->assertSame('oABC', $openid);
        Http::assertSent(function ($request) {
            return $request['appid'] === 'wx123'
                && $request['secret'] === 'app-secret'
                && $request['js_code'] === 'login-code'
                && $request['grant_type'] === 'authorization_code';
        });
    }

    public function test_it_rejects_an_invalid_code(): void
    {
        Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => Http::response([
                'errcode' => 40029,
                'errmsg' => 'invalid code',
            ]),
        ]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('登录 code 无效或已使用，请重新进入小程序');

        WechatMiniSession::openid('wx123', 'app-secret', 'bad-code');
    }

    public function test_it_requires_a_login_code(): void
    {
        Http::fake();

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('请提供小程序登录 code');

        try {
            WechatMiniSession::openid('wx123', 'app-secret', ' ');
        } finally {
            Http::assertNothingSent();
        }
    }
}
