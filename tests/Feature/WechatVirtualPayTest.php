<?php

namespace Tests\Feature;

use App\Http\Middleware\DeviceEnvRiskMiddleware;
use App\Models\MemberOrder;
use App\Models\User;
use App\Support\Utils\Token;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class WechatVirtualPayTest extends TestCase
{
    private const ROOT = '/api/payment/mini/virtual/';
    private const APP_ID = 'wx0123456789abcdef';
    private const PUSH_TOKEN = 'push-token';
    private const AES_KEY = '01234567890123456789012345678901';

    private array $appHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(DeviceEnvRiskMiddleware::class);
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'api_obfuscation.enabled' => false,
            'app.key' => 'base64:' . base64_encode(str_repeat('a', 32)),
            'wechat_virtual_pay.apps.501' => [
                'mini_app_id' => self::APP_ID,
                'mini_app_secret' => 'test-app-secret',
                'offer_id' => '12345678',
                'app_key' => 'test-app-key',
                'push_token' => self::PUSH_TOKEN,
                'push_aes_key' => rtrim(base64_encode(self::AES_KEY), '='),
                'products' => [
                    10 => ['kind' => 'light_pack', 'product_id' => 'light_warm', 'entitlement' => 'warm'],
                    11 => ['kind' => 'member', 'product_id' => 'member_month'],
                ],
            ],
        ]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_05_05_120000_create_app_api_obfuscation_profiles_table.php'))->up();
        (require database_path('migrations/2024_02_14_133327_create_member_products_table.php'))->up();
        Schema::table('member_products', function (Blueprint $table) {
            $table->integer('sort')->default(0);
        });
        (require database_path('migrations/2026_12_09_000001_create_wechat_virtual_orders_table.php'))->up();
        $this->createMemberTables();
        DB::table('users')->insert([
            ['id' => 7, 'app_id' => 501],
            ['id' => 8, 'app_id' => 501],
        ]);
        foreach ([10 => '暖色光色包', 11 => '月度会员'] as $id => $name) {
            DB::table('member_products')->insert([
                'id' => $id, 'app_id' => 501, 'name' => $name, 'price' => 6.00, 'ot_price' => 6.00,
                'validity_type' => 'month', 'validity' => 1, 'give_type' => '', 'give_validity' => 0,
                'pay_cycle' => '', 'pay_cycle_val' => 0, 'grace_period_type' => '', 'grace_period' => 0,
                'platform' => 'all', 'pay_product_id' => 'client-product-' . $id, 'create_time' => time(),
            ]);
        }
        $this->appHeaders = [
            'App-Id' => '501',
            'Token' => Token::generate(['user_id' => 7]),
            'Platform' => 'android',
            'Market-Channel' => 'android',
            'App-Version' => '1.0.0',
        ];
        Http::preventStrayRequests();
    }

    public function test_light_pack_fulfillment_requires_a_valid_push_for_the_signed_order(): void
    {
        $this->migrateVirtualPayments();
        $app = config('wechat_virtual_pay.apps.501');
        unset($app['mini_app_id'], $app['mini_app_secret']);
        config(['wechat_virtual_pay.apps.501' => $app]);
        Schema::create('app_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id');
            $table->string('pay_channel');
            $table->string('pay_type');
            $table->string('pay_app_id');
            $table->string('app_secret');
            $table->boolean('status');
            $table->integer('sort')->default(0);
        });
        DB::table('app_payments')->insert([
            'app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'mini', 'pay_app_id' => self::APP_ID,
            'app_secret' => 'test-app-secret', 'status' => true,
        ]);
        Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => fn (Request $request) => Http::response([
                'openid' => $request['js_code'] === 'other-code' ? 'other-openid' : 'payer-openid',
                'session_key' => 'test-session-key',
            ]),
            'https://api.weixin.qq.com/cgi-bin/stable_token' => Http::response(['access_token' => 'wx-token']),
            'https://api.weixin.qq.com/wxa/generate_urllink*' => Http::response(['url_link' => 'https://wxaurl.cn/test']),
        ]);
        $requestId = (string) Str::uuid();
        $order = $this->order(10, $requestId);
        $this->assertSame($order['order_no'], $this->order(10, $requestId)['order_no']);
        $this->assertSame($order['order_no'], $this->order(10)['order_no']);

        $this->postJson('/api/payment/mini/url-link', ['order_no' => $order['order_no'], 'env_version' => 'trial'], $this->appHeaders)
            ->assertJsonPath('data.url_link', 'https://wxaurl.cn/test');
        Http::assertSent(function (Request $request) use ($order) {
            if (!str_contains($request->url(), 'generate_urllink')) {
                return false;
            }
            parse_str($request['query'], $query);

            return $request['path'] === 'pages/pay/index' && $request['env_version'] === 'trial'
                && $query['order_no'] === $order['order_no'] && isset($query['payment_token']);
        });

        $this->postJson(self::ROOT . 'prepay', ['order_no' => $order['order_no'], 'payment_token' => 'wrong', 'code' => 'code'])
            ->assertJsonPath('status', 400);
        $signed = $this->prepay($order);
        $this->assertSame('short_series_goods', $signed['mode']);
        $this->assertSame([
            'attach' => $order['order_no'], 'buyQuantity' => 1, 'currencyType' => 'CNY', 'env' => 0,
            'goodsPrice' => 600, 'offerId' => '12345678', 'outTradeNo' => $order['order_no'], 'productId' => 'light_warm',
        ], json_decode($signed['signData'], true));
        $this->assertSame(hash_hmac('sha256', 'requestVirtualPayment&' . $signed['signData'], 'test-app-key'), $signed['paySig']);
        $this->assertSame(hash_hmac('sha256', $signed['signData'], 'test-session-key'), $signed['signature']);
        $this->postJson(self::ROOT . 'prepay', $this->credentials($order) + ['code' => 'other-code'])
            ->assertJsonPath('status', 400);
        $this->postJson(self::ROOT . 'status', $this->credentials($order))->assertJsonPath('data.status', 'pending');
        $this->postJson(self::ROOT . 'entitlements', [], $this->appHeaders)->assertJsonPath('data.light_packs', []);

        $parts = [self::PUSH_TOKEN, '1234', 'nonce'];
        sort($parts, SORT_STRING);
        $this->get(self::ROOT . 'notify/' . self::APP_ID . '?timestamp=1234&nonce=nonce&echostr=echo&signature=' . sha1(implode($parts)))
            ->assertOk()->assertContent('echo');
        $notification = $this->delivery($order, 'light_warm');
        $wrongPrice = $notification;
        $wrongPrice['GoodsInfo']['OrigPrice'] = 500;
        $this->push($notification, self::APP_ID, 'bad-signature')->assertForbidden();
        $this->push($notification, 'wxotherappid')->assertForbidden();
        $this->push($wrongPrice)->assertJsonPath('ErrCode', 1);
        $this->push($notification)->assertOk()->assertContent('success');
        $this->push($notification)->assertOk()->assertContent('success');

        $this->postJson(self::ROOT . 'status', $this->credentials($order))
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.entitlement', 'warm');
        $this->postJson(self::ROOT . 'entitlements', [], $this->appHeaders)->assertJsonPath('data.light_packs', ['warm']);
        $other = ['Token' => Token::generate(['user_id' => 8])] + $this->appHeaders;
        $this->postJson(self::ROOT . 'entitlements', [], $other)->assertJsonPath('data.light_packs', []);
        $this->postJson(self::ROOT . 'order-status', ['order_no' => $order['order_no']], $other)->assertJsonPath('status', 400);
        $this->assertDatabaseCount('wechat_virtual_orders', 0);
        $this->assertDatabaseCount('member_orders', 1);
        $this->assertFalse(User::query()->findOrFail(7)->is_vip);
    }

    public function test_reconciliation_retries_wechat_acknowledgment_without_granting_membership_twice(): void
    {
        $this->migrateVirtualPayments();
        $this->postJson('/api/member/list', [], $this->appHeaders)->assertJsonFragment([
            'id' => 11, 'pay_product_id' => 'client-product-11', 'price' => 6,
        ]);
        $this->freezeTime();
        $confirmPath = 'https://api.weixin.qq.com/xpay/notify_provide_goods*';
        $queryPath = 'https://api.weixin.qq.com/xpay/query_order*';
        $order = $this->order(11);
        $this->assertDatabaseHas('member_orders', [
            'order_no' => $order['order_no'], 'product_id' => 11, 'pay_status' => 'unpaid', 'member_price' => 6,
        ]);
        $this->postJson('/api/payment/order', [
            'order_no' => $order['order_no'], 'order_type' => 'member', 'pay_channel' => 'wechat', 'pay_type' => 'mini',
        ], $this->appHeaders)->assertJsonPath('status', 400);
        Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => Http::response([
                'openid' => 'payer-openid', 'session_key' => 'test-session-key',
            ]),
            'https://api.weixin.qq.com/cgi-bin/stable_token' => Http::response(['access_token' => 'wx-token']),
            $queryPath => Http::response(['errcode' => 0, 'order' => [
                'status' => 2, 'order_type' => 0, 'order_id' => $order['order_no'],
                'order_fee' => 600, 'paid_fee' => 600, 'wxpay_order_id' => 'wx-pay-id',
            ]]),
            $confirmPath => Http::sequence()->push(['errcode' => -1])->push(['errcode' => 0]),
        ]);
        $this->prepay($order);
        $this->travel(5)->minutes();
        $this->artisan('wechat-virtual-pay:reconcile')->assertSuccessful();

        $member = User::query()->findOrFail(7);
        $this->assertTrue($member->is_vip);
        $this->assertSame(today()->endOfDay()->addMonth()->timestamp, $member->overdue_time);
        $this->assertSame('mini_virtual', MemberOrder::query()->firstOrFail()->pay_source);
        $this->assertNotNull(MemberOrder::query()->firstOrFail()->wechat_virtual_next_check_at);

        $this->travel(5)->minutes();
        $this->artisan('wechat-virtual-pay:reconcile')->assertSuccessful();
        $this->push($this->delivery($order, 'member_month'))->assertContent('success');
        $this->assertSame($member->overdue_time, $member->refresh()->overdue_time);
        $this->assertNull(MemberOrder::query()->firstOrFail()->wechat_virtual_next_check_at);
        $this->assertDatabaseCount('member_orders', 1);
        $this->postJson('/api/payment/order/status', ['order_no' => $order['order_no']], $this->appHeaders)
            ->assertJsonPath('data.pay_status', 'paid');
        Http::assertSent(function (Request $request) use ($order) {
            if (parse_url($request->url(), PHP_URL_PATH) !== '/xpay/query_order') {
                return false;
            }
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request['order_id'] === $order['order_no'] && $request['openid'] === 'payer-openid'
                && $query['pay_sig'] === hash_hmac('sha256', '/xpay/query_order&' . $request->body(), 'test-app-key');
        });
    }

    public function test_migration_keeps_existing_paid_member_order_and_restores_pending_virtual_order(): void
    {
        $paidOrderNo = 'V1234567890123456789';
        $pendingOrderNo = 'V2234567890123456789';
        $existingOrder = DB::table('member_orders')->insertGetId([
            'order_no' => $paidOrderNo, 'app_id' => 501, 'user_id' => 7, 'product_id' => 11,
            'pay_source' => 'mini_virtual', 'pay_status' => 'paid', 'trade_no' => 'existing-trade',
            'paid' => true, 'member_price' => 6, 'pay_price' => 6,
        ]);
        $snapshot = ['type' => 1, 'member_type' => 'month', 'quantity' => 1, 'version' => '1.0.0'];
        $current = [
            'app_id' => 501, 'user_id' => 7, 'product_id' => 11, 'mini_app_id' => self::APP_ID,
            'offer_id' => '12345678', 'env' => 0, 'openid' => 'payer-openid', 'wechat_product_id' => 'member_month',
            'product_name' => '月度会员', 'amount' => 600, 'member_order' => json_encode($snapshot),
        ];
        DB::table('wechat_virtual_orders')->insert($current + [
            'order_no' => $paidOrderNo, 'request_id' => (string) Str::uuid(), 'status' => 'paid', 'paid_amount' => 600,
        ]);
        $requestId = (string) Str::uuid();
        DB::table('wechat_virtual_orders')->insert($current + [
            'order_no' => $pendingOrderNo, 'request_id' => $requestId, 'status' => 'pending',
            'signed_at' => now(), 'next_check_at' => now()->addMinutes(5),
        ]);

        $this->migrateVirtualPayments();

        $this->assertDatabaseCount('member_orders', 2);
        $this->assertDatabaseHas('member_orders', [
            'id' => $existingOrder, 'trade_no' => 'existing-trade', 'pay_status' => 'paid',
            'wechat_virtual_product_id' => 'member_month',
        ]);
        $this->assertDatabaseHas('member_orders', [
            'order_no' => $pendingOrderNo, 'member_type' => 'month', 'quantity' => 1,
            'pay_status' => 'unpaid', 'wechat_virtual_openid' => 'payer-openid',
        ]);
        $this->assertSame($pendingOrderNo, $this->order(11, $requestId)['order_no']);
        $this->assertFalse(User::query()->findOrFail(7)->is_vip);
    }

    private function migrateVirtualPayments(): void
    {
        (require database_path('migrations/2026_12_10_000001_move_wechat_virtual_payments_to_member_orders.php'))->up();
    }

    private function order(int $product, ?string $requestId = null): array
    {
        return $this->postJson('/api/member/order', [
            'product_id' => $product, 'pay_type' => 'mini_virtual', 'request_id' => $requestId ?? (string) Str::uuid(),
        ], $this->appHeaders)->assertJsonPath('status', 200)->json('data');
    }

    private function prepay(array $order): array
    {
        return $this->postJson(self::ROOT . 'prepay', $this->credentials($order) + ['code' => 'test-code'])
            ->assertJsonPath('status', 200)->json('data');
    }

    private function credentials(array $order): array
    {
        return ['order_no' => $order['order_no'], 'payment_token' => $order['payment_token']];
    }

    private function delivery(array $order, string $product): array
    {
        return [
            'Event' => 'xpay_goods_deliver_notify',
            'OutTradeNo' => $order['order_no'],
            'OpenId' => 'payer-openid',
            'Env' => 0,
            'GoodsInfo' => [
                'ProductId' => $product, 'Quantity' => 1, 'OrigPrice' => 600,
                'ActualPrice' => 600, 'Attach' => $order['order_no'],
            ],
        ];
    }

    private function push(array $message, string $appId = self::APP_ID, ?string $signature = null)
    {
        $json = json_encode($message, JSON_THROW_ON_ERROR);
        $plaintext = str_repeat('a', 16) . pack('N', strlen($json)) . $json . $appId;
        $padding = 32 - strlen($plaintext) % 32;
        $encrypted = base64_encode(openssl_encrypt(
            $plaintext . str_repeat(chr($padding), $padding),
            'aes-256-cbc',
            self::AES_KEY,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
            substr(self::AES_KEY, 0, 16)
        ));
        $parts = [self::PUSH_TOKEN, '1234', 'nonce', $encrypted];
        sort($parts, SORT_STRING);
        $url = self::ROOT . 'notify/' . self::APP_ID . '?timestamp=1234&nonce=nonce&msg_signature='
            . ($signature ?? sha1(implode($parts)));

        return $this->postJson($url, ['Encrypt' => $encrypted]);
    }

    private function createMemberTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id');
            $table->boolean('is_del')->default(false);
            $table->boolean('is_vip')->default(false);
            $table->unsignedInteger('vip_type')->default(0);
            $table->unsignedInteger('overdue_time')->default(0);
            $table->dateTime('expires_date')->nullable();
            $table->unsignedInteger('update_time')->nullable();
        });
        Schema::create('member_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 20)->unique();
            foreach (['app_id', 'user_id', 'type', 'quantity', 'product_id', 'pay_time'] as $name) {
                $table->integer($name)->nullable();
            }
            foreach (['member_type', 'product_name', 'market_channel', 'version', 'ip', 'region', 'currency',
                'trade_no', 'member_status', 'mch_id', 'pay_type', 'pay_source'] as $name) {
                $table->string($name)->nullable();
            }
            foreach (['product_price', 'member_price', 'pay_price'] as $name) {
                $table->decimal($name)->nullable();
            }
            $table->boolean('paid')->default(false);
            $table->boolean('is_permanent')->default(false);
            $table->unsignedTinyInteger('refund_status')->default(0);
            $table->string('pay_status')->default('unpaid');
            $table->timestamps();
        });
    }
}
