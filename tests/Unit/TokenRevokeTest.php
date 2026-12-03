<?php

namespace Tests\Unit;

use App\Exceptions\AuthException;
use App\Support\Utils\Token;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TokenRevokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_revoke_user_kicks_existing_token_without_affecting_other_users_or_a_later_login(): void
    {
        $old = Token::generate(['user_id' => 7, 'login_way' => 'account', 'is_reg' => 1], 'old-token');
        $payload = json_decode(cache('api-token:old-token'), true);
        $payload['ita'] = time() - 30;
        cache()->put('api-token:old-token', json_encode($payload), Token::ttl);

        $other = Token::generate(['user_id' => 8], 'other-token');

        Token::revokeUser(7);

        try {
            Token::verify($old);
            $this->fail('revoked token should not verify');
        } catch (AuthException $e) {
            $this->assertSame('登录失效，请重新登录', $e->getMessage());
        }

        $this->assertNotEmpty(cache('api-token:old-token'));
        $this->assertSame(8, Token::verify($other)['user_id']);

        cache()->put('api-token-revoke:7', time() - 5, Token::ttl * 2);
        $fresh = Token::generate(['user_id' => 7, 'login_way' => 'account', 'is_reg' => 1], 'fresh-token');

        $this->assertSame(7, Token::verify($fresh)['user_id']);
    }
}
