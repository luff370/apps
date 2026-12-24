<?php

namespace Tests\Feature;

use App\Http\Middleware\DeviceEnvRiskMiddleware;
use App\Http\Middleware\AdminAuthMiddleware;
use App\Http\Middleware\AdminLogMiddleware;
use App\Models\AppPayment;
use App\Models\MemberOrder;
use App\Models\User;
use App\Models\WechatVirtualOrder;
use App\Services\Order\PaymentService;
use App\Support\Utils\Token;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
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
        ]);
        DB::purge('sqlite');
        (require database_path('migrations/2026_05_05_120000_create_app_api_obfuscation_profiles_table.php'))->up();
        (require database_path('migrations/2024_02_14_133327_create_member_products_table.php'))->up();
        Schema::table('member_products', function (Blueprint $table) {
            $table->integer('sort')->default(0);
        });
        $this->createMemberTables();
        $this->createAppPaymentsTable();
        DB::table('users')->insert([
            ['id' => 7, 'app_id' => 501],
            ['id' => 8, 'app_id' => 501],
        ]);
        foreach ([10 => '季度会员', 11 => '月度会员'] as $id => $name) {
            DB::table('member_products')->insert([
                'id' => $id, 'app_id' => 501, 'name' => $name, 'price' => 6.00, 'ot_price' => 6.00,
                'validity_type' => 'month', 'validity' => $id === 10 ? 3 : 1, 'give_type' => '', 'give_validity' => 0,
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

    public function test_payment_channels_add_virtual_payment_when_configured_for_the_client_version(): void
    {
        $this->migrateVirtualPayments();
        $this->createMiniPaymentChannel();
        $supportedHeaders = ['App-Version' => '2.0.0'] + $this->appHeaders;
        $this->postJson('/api/payment/channels', [], $supportedHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_type', 'mini');

        $virtual = $this->createVirtualPaymentChannel(['support_version' => '2.0.0']);

        $this->postJson('/api/payment/channels', [], $this->appHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_type', 'mini');

        $this->postJson('/api/payment/channels', [], $supportedHeaders)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.mini_original_id', 'gh_test')
            ->assertJsonPath('data.0', [
                'pay_channel' => 'wechat',
                'pay_channel_name' => '微信支付',
                'pay_type' => 'mini_virtual',
                'pay_type_name' => '小程序虚拟支付',
                'pay_app_id' => self::APP_ID,
                'mini_path' => 'pages/pay/index',
            ]);

        $virtual->update(['status' => false]);
        $this->postJson('/api/payment/channels', [], $supportedHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_type', 'mini');

        DB::table('app_payments')->where('pay_type', 'mini')->update(['status' => false]);
        $virtual->update(['status' => true]);
        $this->postJson('/api/payment/channels', [], $supportedHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_type', 'mini_virtual');
    }

    private function createMiniPaymentChannel(): void
    {
        DB::table('app_payments')->insert([
            'app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'mini', 'pay_app_id' => self::APP_ID,
            'app_secret' => 'test-app-secret', 'status' => true, 'mini_original_id' => 'gh_test',
        ]);
    }

    private function createVirtualPaymentChannel(array $attributes = []): AppPayment
    {
        return AppPayment::query()->create($attributes + [
            'app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'mini_virtual',
            'pay_app_id' => self::APP_ID, 'mch_id' => '310000001', 'status' => true,
            'virtual_config' => [
                'app_secret' => 'test-app-secret', 'offer_id' => '12345678', 'app_key' => 'test-app-key',
                'push_token' => self::PUSH_TOKEN, 'push_aes_key' => rtrim(base64_encode(self::AES_KEY), '='),
            ],
        ]);
    }

    private function createAppPaymentsTable(): void
    {
        Schema::create('app_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id');
            $table->string('pay_channel');
            $table->string('pay_type');
            $table->string('pay_app_id');
            $table->string('mini_original_id')->nullable();
            $table->string('mch_id')->nullable();
            $table->string('support_version')->nullable();
            $table->string('app_secret')->nullable();
            $table->string('return_url')->default('');
            $table->string('notify_url')->default('');
            $table->string('remark')->default('');
            $table->boolean('status');
            $table->integer('sort')->default(0);
            $table->unsignedInteger('create_time')->nullable();
            $table->unsignedInteger('update_time')->nullable();
        });
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_virtual_platform_limits_new_payments_but_not_status_or_delivery(): void
    {
        $this->migrateVirtualPayments();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        $channel = $this->createVirtualPaymentChannel(['platform' => 'android']);
        $harmony = ['Platform' => 'hongmeng'] + $this->appHeaders;
        $this->postJson('/api/payment/channels', [], $harmony)->assertJsonCount(0, 'data');
        $this->postJson('/api/payment/channels', [], $this->appHeaders)->assertJsonPath('data.0.pay_type', 'mini_virtual');
        $id = (string) Str::uuid();
        $input = ['product_id' => 11, 'pay_type' => 'mini_virtual', 'request_id' => $id];
        $blocked = '当前平台未开放微信虚拟支付';
        $this->postJson('/api/member/order', $input, $harmony)->assertJsonPath('msg', $blocked);
        $this->assertDatabaseCount('member_orders', 0);
        $order = $this->order(11, $id);
        $this->postJson(self::ROOT . 'order', $input, $harmony)->assertJsonPath('msg', $blocked);
        foreach (['/api/payment/mini/url-link', self::ROOT . 'url-link'] as $url) {
            $this->postJson($url, ['order_no' => $order['order_no']], $harmony)->assertJsonPath('msg', $blocked);
        }
        Http::fake(['https://api.weixin.qq.com/sns/jscode2session*' => Http::response([
            'openid' => 'payer-openid', 'session_key' => 'test-session-key',
        ])]);
        $this->prepay($order);
        // 原凭证只包含过期时间和签名。平台切换只限制新发起的请求。
        [$expires] = explode('.', $order['payment_token']);
        $this->assertSame($expires . '.' . hash_hmac('sha256',
            "wechat_virtual_pay|{$order['order_no']}|{$expires}", app('encrypter')->getKey()), $order['payment_token']);
        $channel->update(['platform' => 'hongmeng']);
        $this->postJson('/api/member/order', $input, $this->appHeaders)->assertJsonPath('msg', $blocked);
        $this->prepay($order);
        $this->postJson(self::ROOT . 'status', $this->credentials($order))->assertJsonPath('status', 200);
        $this->postJson(self::ROOT . 'order', $input, $harmony)->assertJsonPath('data.order_no', $order['order_no']);
        $this->push($this->delivery($order, 'member_month'))->assertContent('success');
        $this->assertDatabaseHas('member_orders', ['order_no' => $order['order_no'], 'pay_status' => 'paid']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_admin_virtual_payment_requires_a_channel_and_confirmed_notification(): void
    {
        $this->migrateVirtualPayments();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        $this->withoutMiddleware([AdminAuthMiddleware::class, AdminLogMiddleware::class]);
        Schema::create('system_apps', fn (Blueprint $table) => $table->id());
        DB::table('system_apps')->insert(['id' => 501]);
        $this->createSystemPaymentsTable();
        DB::table('system_payments')->insert([
            ['mch_id' => '310000001', 'type' => 'wechat', 'is_enable' => true],
            ['mch_id' => '310000002', 'type' => 'wechat', 'is_enable' => false],
            ['mch_id' => '310000003', 'type' => 'alipay', 'is_enable' => true],
        ]);
        $input = [
            'app_id' => 501,
            'pay_channel' => 'wechat',
            'pay_type' => 'mini_virtual',
            'pay_app_id' => self::APP_ID,
            'mch_id' => '310000001',
            'support_version' => '2.0.0',
            'platform' => 'android',
            'virtual_offer_id' => '87654321',
            'virtual_app_key' => 'configured-app-key',
            'virtual_app_secret' => 'configured-app-secret',
            'virtual_push_token' => 'AdminPushToken',
            'virtual_push_aes_key' => rtrim(base64_encode(self::AES_KEY), '='),
        ];
        $ordinaryInput = [
            'app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'mini', 'pay_app_id' => self::APP_ID,
            'app_secret' => 'ordinary-app-secret', 'mini_original_id' => 'gh_test', 'mch_id' => '310000001',
        ];
        foreach ([$ordinaryInput, $input] as $paymentInput) {
            foreach (['310000002', '310000003'] as $unavailableChannel) {
                $this->postJson('/admin/app/payment', ['mch_id' => $unavailableChannel] + $paymentInput)
                    ->assertJsonPath('status', 400)
                    ->assertJsonPath('msg', '请选择已启用的支付通道');
            }
        }
        $missingPush = array_diff_key($input, array_flip(['virtual_push_token', 'virtual_push_aes_key']));
        $this->postJson('/admin/app/payment', $missingPush)
            ->assertJsonPath('msg', '请填写支付成功通知的 Token 和有效的 EncodingAESKey');
        $this->postJson('/admin/app/payment', $input)->assertJsonPath('status', 200);
        $payment = AppPayment::query()->wechatVirtual()->sole();
        $this->assertSame('310000001', $payment->mch_id);
        $this->assertStringNotContainsString('configured-app-key', $payment->getRawOriginal('virtual_config'));
        $this->assertStringNotContainsString('configured-app-secret', $payment->getRawOriginal('virtual_config'));
        $this->assertSame('configured-app-key', $payment->virtual_config['app_key']);
        $this->getJson('/admin/app/payment/' . $payment->id)
            ->assertJsonPath('data.platform', 'android')
            ->assertJsonPath('data.virtual_offer_id', '87654321')
            ->assertJsonPath('data.mch_id', '310000001')
            ->assertJsonMissingPath('data.virtual_env')
            ->assertJsonMissingPath('data.virtual_config')
            ->assertJsonMissingPath('data.virtual_app_key')
            ->assertJsonMissingPath('data.app_secret');
        $this->postJson('/admin/app/payment', $input)->assertJsonPath('status', 400);
        $this->postJson('/api/payment/channels', [], $this->appHeaders)->assertJsonCount(0, 'data');
        $this->postJson('/api/payment/channels', [], ['App-Version' => '2.0.0'] + $this->appHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_type', 'mini_virtual');
        $parts = ['AdminPushToken', '1234', 'nonce'];
        sort($parts, SORT_STRING);
        $this->get(self::ROOT . 'notify/' . self::APP_ID . '?timestamp=1234&nonce=nonce&echostr=echo&signature=' . sha1(implode($parts)))
            ->assertOk()->assertContent('echo');

        $this->freezeTime();
        $order = $this->order(11);
        Http::fake([
            'https://api.weixin.qq.com/sns/jscode2session*' => Http::response([
                'openid' => 'payer-openid', 'session_key' => 'test-session-key',
            ]),
        ]);
        $signed = $this->prepay($order);
        $signData = json_decode($signed['signData'], true);
        $this->assertSame('87654321', $signData['offerId']);
        $this->assertSame(0, $signData['env']);
        $this->assertSame(hash_hmac('sha256', 'requestVirtualPayment&' . $signed['signData'], 'configured-app-key'), $signed['paySig']);
        $this->assertSame(now()->addMinutes(5)->timestamp, WechatVirtualOrder::query()->sole()->next_check_at->timestamp);
        $this->assertFalse(User::query()->findOrFail(7)->is_vip);

        $this->putJson('/admin/app/payment/' . $payment->id . '/set_status/0')->assertJsonPath('status', 200);
        $this->postJson('/api/payment/channels', [], ['App-Version' => '2.0.0'] + $this->appHeaders)->assertJsonCount(0, 'data');
        $edit = [
            'id' => $payment->id, 'platform' => 'hongmeng', 'virtual_app_key' => '', 'virtual_app_secret' => '',
            'virtual_push_token' => '', 'virtual_push_aes_key' => '',
        ] + $input;
        $this->postJson('/admin/app/payment', $edit)->assertJsonPath('status', 200);
        $this->assertSame('configured-app-key', $payment->refresh()->virtual_config['app_key']);
        $this->assertSame('hongmeng', $payment->platform);
        $this->assertFalse((bool) $payment->status);
        $this->getJson('/admin/app/payment/' . $payment->id)
            ->assertJsonMissingPath('data.virtual_push_token')
            ->assertJsonMissingPath('data.virtual_push_aes_key');
        $this->push($this->delivery($order, 'member_month'), token: 'AdminPushToken')->assertContent('success');
        $this->assertTrue(User::query()->findOrFail(7)->is_vip);
        $this->assertDatabaseHas('member_orders', ['order_no' => $order['order_no'], 'pay_status' => 'paid']);
        $this->assertNull(WechatVirtualOrder::query()->sole()->next_check_at);
        $this->travel(5)->minutes();
        $this->artisan('wechat-virtual-pay:reconcile')->assertSuccessful();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/xpay/query_order'));

        $this->postJson('/admin/app/payment', $ordinaryInput)->assertJsonPath('status', 200);
        $this->assertDatabaseHas('app_payments', ['app_id' => 501, 'pay_type' => 'mini', 'mch_id' => '310000001']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_unreadable_virtual_credentials_allow_basic_details_but_no_save_or_copy(): void
    {
        $this->migrateVirtualPayments();
        $this->withoutMiddleware([AdminAuthMiddleware::class, AdminLogMiddleware::class]);
        Schema::create('system_apps', fn (Blueprint $table) => $table->id());
        DB::table('system_apps')->insert([['id' => 501], ['id' => 502]]);
        $this->createSystemPaymentsTable();
        DB::table('system_payments')->insert(['mch_id' => '310000001', 'type' => 'wechat', 'is_enable' => true]);
        $payment = $this->createVirtualPaymentChannel(['status' => false]);
        $other = new \Illuminate\Encryption\Encrypter(random_bytes(32), 'AES-256-CBC');
        $ciphertext = $other->encryptString('{"offer_id":"87654321"}');
        DB::table('app_payments')->where('id', $payment->id)->update(['virtual_config' => $ciphertext]);
        $url = '/admin/app/payment/' . $payment->id;
        $message = '虚拟支付配置无法解密，请核对当前环境的 APP_KEY 和原始配置';
        $this->getJson($url)->assertJsonPath('status', 200)
            ->assertJsonPath('data.id', $payment->id)->assertJsonPath('data.virtual_config_error', $message)
            ->assertJsonMissingPath('data.virtual_config')->assertJsonMissingPath('data.virtual_offer_id')
            ->assertJsonMissingPath('data.app_secret');
        $this->postJson('/admin/app/payment', $payment->only(['id', 'app_id', 'pay_channel', 'pay_type', 'pay_app_id', 'mch_id'])
            + ['virtual_offer_id' => '12345'])->assertJsonPath('msg', $message);
        $this->postJson($url . '/copy', ['target_app_id' => 502])->assertJsonPath('msg', $message);
        $this->assertSame($ciphertext, $payment->fresh()->getRawOriginal('virtual_config'));
        $this->assertDatabaseMissing('app_payments', ['app_id' => 502]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_admin_copies_virtual_payment_credentials_without_overwriting_or_exposing_them(): void
    {
        $this->migrateVirtualPayments();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        $this->withoutMiddleware([AdminAuthMiddleware::class, AdminLogMiddleware::class]);
        Schema::create('system_apps', fn (Blueprint $table) => $table->id());
        DB::table('system_apps')->insert([['id' => 501], ['id' => 502], ['id' => 503]]);
        $this->createSystemPaymentsTable();
        DB::table('system_payments')->insert(['mch_id' => '310000001', 'type' => 'wechat', 'is_enable' => true]);
        $source = $this->createVirtualPaymentChannel(['platform' => 'android', 'support_version' => '2.6.6', 'sort' => 4, 'remark' => '原配置']);
        $existing = $this->createVirtualPaymentChannel([
            'app_id' => 503, 'pay_app_id' => 'wxfedcba9876543210', 'status' => false,
        ])->refresh();
        $copyUrl = '/admin/app/payment/' . $source->id . '/copy';

        $this->postJson($copyUrl)->assertJsonPath('msg', '请选择目标应用');
        $this->postJson($copyUrl, ['target_app_id' => 504])->assertJsonPath('msg', '请选择有效的所属应用');
        $this->postJson($copyUrl, ['target_app_id' => 503])
            ->assertJsonPath('msg', '该应用已配置小程序虚拟支付，请编辑现有配置');
        $this->assertSame($existing->getRawOriginal(), $existing->fresh()->getRawOriginal());

        $this->postJson($copyUrl, ['target_app_id' => 502])
            ->assertExactJson(['status' => 200, 'msg' => '复制成功，新配置默认停用', 'data' => null]);
        $copied = AppPayment::query()->wechatVirtual()->where('app_id', 502)->sole();
        $copiedFields = ['platform', 'pay_app_id', 'mch_id', 'support_version', 'sort', 'remark', 'notify_url'];
        $this->assertSame($source->fresh()->only($copiedFields), $copied->only($copiedFields));
        $this->assertFalse((bool) $copied->status);
        $this->assertEquals($source->virtual_config, $copied->virtual_config);
        $this->assertNotSame($source->getRawOriginal('virtual_config'), $copied->getRawOriginal('virtual_config'));
        $this->getJson('/admin/app/payment/' . $copied->id)
            ->assertJsonPath('data.virtual_offer_id', $source->virtual_config['offer_id'])
            ->assertJsonMissingPath('data.virtual_config')
            ->assertJsonMissingPath('data.app_secret')
            ->assertJsonMissingPath('data.virtual_app_secret')
            ->assertJsonMissingPath('data.virtual_app_key')
            ->assertJsonMissingPath('data.virtual_push_token')
            ->assertJsonMissingPath('data.virtual_push_aes_key');

        $this->postJson($copyUrl, ['target_app_id' => 502])
            ->assertJsonPath('msg', '该应用已配置小程序虚拟支付，请编辑现有配置');
        $this->assertSame($copied->getRawOriginal(), $copied->fresh()->getRawOriginal());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_all_payment_types_use_enabled_merchants_of_the_selected_channel(): void
    {
        $this->withoutMiddleware([AdminAuthMiddleware::class, AdminLogMiddleware::class]);
        $this->createSystemPaymentsTable();
        $types = ['wechat' => ['h5', 'app', 'mini'], 'alipay' => ['h5', 'app'], 'apple' => ['app'], 'google' => ['app']];

        foreach ($types as $channel => $payTypes) {
            $enabled = $channel === 'wechat' ? '310000001' : "{$channel}.enabled";
            $disabled = $channel === 'wechat' ? '310000002' : "{$channel}.disabled";
            DB::table('system_payments')->insert([
                ['mch_id' => $enabled, 'type' => $channel, 'is_enable' => true],
                ['mch_id' => $disabled, 'type' => $channel, 'is_enable' => false],
            ]);
            $this->getJson("/admin/system/payment?type={$channel}&is_enable=1")
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.mch_id', $enabled);

            foreach ($payTypes as $type) {
                $input = [
                    'app_id' => 501, 'pay_channel' => $channel, 'pay_type' => $type, 'pay_app_id' => self::APP_ID,
                    'app_secret' => 'test-app-secret', 'mini_original_id' => 'gh_test',
                ];
                $this->postJson('/admin/app/payment', $input + ['mch_id' => $disabled])
                    ->assertJsonPath('msg', '请选择已启用的支付通道');
                $this->postJson('/admin/app/payment', $input + ['mch_id' => $enabled])->assertJsonPath('status', 200);
                $this->assertDatabaseHas('app_payments', ['pay_channel' => $channel, 'pay_type' => $type, 'mch_id' => $enabled]);
            }
        }
        $this->getJson('/admin/system/payment')->assertJsonCount(8, 'data');

        $legacy = AppPayment::query()->where(['pay_channel' => 'wechat', 'pay_type' => 'mini'])->sole();
        DB::table('system_payments')->where('mch_id', $legacy->mch_id)->update(['is_enable' => false]);
        $edit = $legacy->only('id', 'app_id', 'pay_channel', 'pay_type', 'pay_app_id');
        $this->postJson('/admin/app/payment', $edit + ['mch_id' => '', 'remark' => '原商户保留'])
            ->assertJsonPath('status', 200);
        $this->assertSame('310000001', $legacy->refresh()->mch_id);
        $this->postJson('/admin/app/payment', $edit + ['mch_id' => '310000002'])
            ->assertJsonPath('msg', '请选择已启用的支付通道');
        $this->postJson('/api/payment/channels', [], $this->appHeaders)->assertJsonFragment(['pay_type' => 'mini']);
    }

    private function createSystemPaymentsTable(): void
    {
        Schema::create('system_payments', function (Blueprint $table) {
            $table->id();
            $table->string('mch_id');
            $table->string('type');
            $table->boolean('is_enable');
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_member_fulfillment_requires_a_valid_push_for_the_signed_order(bool $useLegacyOrderNumber): void
    {
        $this->migrateVirtualPayments();
        $this->createVirtualPaymentChannel();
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
        $this->assertMatchesRegularExpression('/^[1-9][0-9]{19}$/D', $order['order_no']);
        if ($useLegacyOrderNumber) {
            $legacyOrderNo = 'V0123456789abcdef012';
            MemberOrder::query()->where('order_no', $order['order_no'])->update(['order_no' => $legacyOrderNo]);
            $order = $this->order(10, $requestId);
            $this->assertSame($legacyOrderNo, $order['order_no']);
        }
        $this->assertSame($order['order_no'], $this->order(10, $requestId)['order_no']);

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
            'goodsPrice' => 600, 'offerId' => '12345678', 'outTradeNo' => $order['order_no'], 'productId' => 'member_quarter',
        ], json_decode($signed['signData'], true));
        $this->assertSame(hash_hmac('sha256', 'requestVirtualPayment&' . $signed['signData'], 'test-app-key'), $signed['paySig']);
        $this->assertSame(hash_hmac('sha256', $signed['signData'], 'test-session-key'), $signed['signature']);
        $this->postJson(self::ROOT . 'prepay', $this->credentials($order) + ['code' => 'other-code'])
            ->assertJsonPath('status', 400);
        $this->postJson(self::ROOT . 'status', $this->credentials($order))->assertJsonPath('data.status', 'pending');
        $this->assertFalse(User::query()->findOrFail(7)->is_vip);
        DB::table('member_products')->where('id', 10)->update(['wechat_virtual_product_id' => 'new_quarter_sku']);

        $parts = [self::PUSH_TOKEN, '1234', 'nonce'];
        sort($parts, SORT_STRING);
        $this->get(self::ROOT . 'notify/' . self::APP_ID . '?timestamp=1234&nonce=nonce&echostr=echo&signature=' . sha1(implode($parts)))
            ->assertOk()->assertContent('echo');
        $notification = $this->delivery($order, 'member_quarter');
        $wrongPrice = $notification;
        $wrongPrice['GoodsInfo']['OrigPrice'] = 500;
        $unknownOrder = $notification;
        $unknownOrder['OutTradeNo'] = 'Vunknown';
        Log::spy();
        $this->push($notification, self::APP_ID, 'bad-signature')->assertForbidden();
        $this->push($notification, 'wxotherappid')->assertForbidden();
        $otherAppId = 'wxfedcba9876543210';
        $this->createVirtualPaymentChannel(['app_id' => 502, 'pay_app_id' => $otherAppId]);
        $this->push($notification, $otherAppId, routeAppId: $otherAppId)->assertJsonPath('ErrCode', 1);
        $this->push($unknownOrder)->assertJsonPath('ErrCode', 1);
        $this->push($wrongPrice)->assertJsonPath('ErrCode', 1);
        Log::shouldHaveReceived('warning')->with('微信虚拟支付通知校验失败', [
            'mini_app_id' => self::APP_ID, 'method' => 'POST', 'reason' => '通知签名不匹配',
        ])->once();
        Log::shouldHaveReceived('error')->with('微信虚拟支付通知到账失败', [
            'mini_app_id' => self::APP_ID, 'order_no' => 'Vunknown', 'original_amount_fen' => 600,
            'paid_amount_fen' => 600, 'reason' => '微信虚拟支付通知的订单号不存在',
        ])->once();
        Log::shouldHaveReceived('error')->with('微信虚拟支付通知到账失败', [
            'mini_app_id' => self::APP_ID, 'order_no' => $order['order_no'], 'original_amount_fen' => 500,
            'paid_amount_fen' => 600, 'reason' => '微信虚拟支付金额与订单不匹配，订单金额 600 分',
        ])->once();
        $this->assertFalse(User::query()->findOrFail(7)->is_vip);
        $this->push($notification)->assertOk()->assertContent('success');
        $member = User::query()->findOrFail(7);
        $this->assertTrue($member->is_vip);
        $this->assertSame(today()->endOfDay()->addMonths(3)->timestamp, $member->overdue_time);
        $this->push($notification)->assertOk()->assertContent('success');
        $this->assertSame($member->overdue_time, $member->refresh()->overdue_time);

        $this->postJson(self::ROOT . 'status', $this->credentials($order))->assertJsonPath('data.status', 'paid');
        $this->postJson('/api/payment/order/status', ['order_no' => $order['order_no']], $this->appHeaders)
            ->assertJsonPath('data.pay_status', 'paid');
        $other = ['Token' => Token::generate(['user_id' => 8])] + $this->appHeaders;
        $this->postJson(self::ROOT . 'order-status', ['order_no' => $order['order_no']], $other)->assertJsonPath('status', 400);
        $this->assertDatabaseCount('wechat_virtual_orders', 1);
        $this->assertDatabaseCount('member_orders', 1);
        $this->assertDatabaseHas('wechat_virtual_orders', [
            'member_order_id' => MemberOrder::query()->firstOrFail()->id,
            'wechat_product_id' => 'member_quarter', 'openid' => 'payer-openid', 'next_check_at' => null,
        ]);
    }

    public function test_reconciliation_retries_wechat_acknowledgment_without_granting_membership_twice(): void
    {
        $this->migrateVirtualPayments();
        $this->createVirtualPaymentChannel();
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
        $this->assertNull(MemberOrder::query()->firstOrFail()->mch_id);
        $this->assertNotNull(WechatVirtualOrder::query()->firstOrFail()->next_check_at);

        $this->travel(5)->minutes();
        $this->artisan('wechat-virtual-pay:reconcile')->assertSuccessful();
        $this->push($this->delivery($order, 'member_month'))->assertContent('success');
        $this->assertSame($member->overdue_time, $member->refresh()->overdue_time);
        $this->assertNull(WechatVirtualOrder::query()->firstOrFail()->next_check_at);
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

    public function test_migration_leaves_existing_member_orders_and_product_data_intact(): void
    {
        $columns = Schema::getColumnListing('member_orders');
        $productColumns = Schema::getColumnListing('member_products');
        $existing = [
            'order_no' => '20261210000000000007', 'app_id' => 501, 'user_id' => 7, 'product_id' => 11,
            'pay_source' => 'mini', 'pay_status' => 'paid', 'mch_id' => '12345678',
        ];
        DB::table('member_orders')->insert($existing);

        $this->migrateVirtualPayments();

        $this->assertSame($columns, Schema::getColumnListing('member_orders'));
        $this->assertSame(
            ['wechat_virtual_product_id'],
            array_values(array_diff(Schema::getColumnListing('member_products'), $productColumns))
        );
        $this->assertDatabaseHas('member_orders', $existing);
        $this->assertDatabaseCount('wechat_virtual_orders', 0);
        $this->assertDatabaseHas('member_products', ['id' => 11, 'pay_product_id' => 'client-product-11', 'price' => 6]);
    }

    public function test_ordinary_payment_settlement_keeps_its_merchant_and_membership_rules(): void
    {
        $this->migrateVirtualPayments();
        $this->freezeTime();
        $payments = app(PaymentService::class);
        $channels = [7 => ['wechat', 'mini'], 8 => ['alipay', 'app']];

        foreach ($channels as $userId => [$channel, $type]) {
            $headers = ['Token' => Token::generate(['user_id' => $userId])] + $this->appHeaders;
            $orderNo = $this->postJson('/api/member/order', ['product_id' => 11], $headers)
                ->assertJsonPath('status', 200)
                ->assertJsonMissingPath('data.payment_token')
                ->json('data.order_no');
            $config = ['business_app_id' => 501, 'pay_channel' => $channel, 'pay_type' => $type, 'mch_id' => '12345678'];

            $payments->paySuccessful($orderNo, 'test-trade', 6, $config);
            $payments->paySuccessful($orderNo, 'test-trade', 6, $config);

            $this->assertDatabaseHas('member_orders', [
                'order_no' => $orderNo, 'pay_type' => $channel, 'pay_source' => $type, 'mch_id' => '12345678',
                'pay_status' => 'paid', 'pay_price' => 6, 'trade_no' => 'test-trade', 'paid' => false,
            ]);
            $member = User::query()->findOrFail($userId);
            $this->assertTrue($member->is_vip);
            $this->assertSame(today()->endOfDay()->addMonth()->timestamp, $member->overdue_time);
        }

        $this->assertDatabaseCount('wechat_virtual_orders', 0);
    }

    #[TestWith([10027, 'android', 'wechat', 'h5'])]
    #[TestWith([10027, 'hongmeng', 'alipay', 'app'])]
    #[TestWith([10056, 'android', 'alipay', 'h5'])]
    #[TestWith([10056, 'hongmeng', 'alipay', 'app'])]
    public function test_platform_payment_selection_and_notifications(int $app, string $platform, string $channel, string $type): void
    {
        (require database_path('migrations/2026_12_24_000001_add_platform_to_member_orders.php'))->up();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        DB::table('users')->where('id', 7)->update(['app_id' => $app]);
        DB::table('member_orders')->insert([
            'app_id' => $app, 'platform' => $platform, 'user_id' => 7, 'order_no' => 'bound',
            'member_price' => 6, 'member_type' => 'month', 'quantity' => 1, 'version' => '2.0',
            'pay_type' => $channel, 'pay_source' => $type, 'mch_id' => '123',
        ]);
        $other = $platform === 'android' ? 'hongmeng' : 'android';
        foreach ([[$platform, '123', '1.0'], [$other, '456', null], [$platform, '789', '3.0'], ['all', '888', null]] as [$os, $merchant, $version]) {
            DB::table('app_payments')->insert([
                'app_id' => $app, 'platform' => $os, 'pay_channel' => $channel, 'pay_type' => $type,
                'mch_id' => $merchant, 'support_version' => $version, 'status' => true, 'pay_app_id' => 'provider',
            ]);
        }
        $order = MemberOrder::firstOrFail();
        $this->assertSame('123', AppPayment::available($app, $platform, $order->version)->sole()->mch_id);
        $this->assertSame('789', AppPayment::available($app, $platform, '3.0')->sole()->mch_id);
        $this->assertSame('888', AppPayment::available($app, $platform, '0.9')->sole()->mch_id);
        $service = app(PaymentService::class);
        $config = ['business_app_id' => $app, 'platform' => $other, 'pay_channel' => $channel, 'pay_type' => $type, 'mch_id' => '123'];
        foreach ([['business_app_id' => 501], ['mch_id' => ''], ['amount' => 5.99], ['amount' => 0]] as $change) {
            try {
                $service->paySuccessful('bound', 'trade', $change['amount'] ?? 6, $change + $config);
                $this->fail('不匹配的通知不应入账');
            } catch (\App\Exceptions\ApiException $e) {
                $this->assertSame('unpaid', $order->refresh()->pay_status);
                $this->assertFalse(User::find(7)->is_vip);
            }
        }
        $service->paySuccessful('bound', 'trade', 6, $config);
        $expiry = User::find(7)->overdue_time;
        $this->assertTrue(User::find(7)->is_vip);
        $service->paySuccessful('bound', 'trade', 6, $config);
        $this->assertSame($expiry, User::find(7)->overdue_time);
        $this->expectException(\App\Exceptions\ApiException::class);
        $service->paySuccessful('bound', 'different', 6, $config);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith(['wechat', 'h5', 'android'])]
    #[TestWith(['alipay', 'app', 'hongmeng'])]
    public function test_async_route_uses_original_config_without_client_headers(string $provider, string $type, string $os): void
    {
        (require database_path('migrations/2026_12_24_000001_add_platform_to_member_orders.php'))->up();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        Schema::create('system_payments', function (Blueprint $table) {
            $table->id();
            $table->string('mch_id');
            $table->string('private_key');
        });
        DB::table('system_payments')->insert(['mch_id' => '123', 'private_key' => 'dummy']);
        DB::table('app_payments')->insert([
            'id' => 101, 'app_id' => 10027, 'platform' => $os, 'pay_channel' => $provider, 'pay_type' => $type,
            'mch_id' => '123', 'status' => false, 'pay_app_id' => 'client',
        ]);
        DB::table('users')->where('id', 7)->update(['app_id' => 10027]);
        DB::table('member_orders')->insert([
            'app_id' => 10027, 'platform' => $os, 'user_id' => 7, 'order_no' => 'notify',
            'member_price' => 6, 'member_type' => 'month', 'quantity' => 1, 'version' => '2.0',
            'pay_type' => $provider, 'pay_source' => $type, 'mch_id' => '0',
        ]);
        $client = \Mockery::mock();
        \Mockery::mock('alias:Yansongda\Pay\Pay')->shouldReceive($provider)->andReturn($client);
        $payload = fn ($id) => $provider === 'wechat'
            ? ['resource' => ['ciphertext' => ['trade_state' => 'SUCCESS', 'appid' => $id, 'mchid' => '123',
                'out_trade_no' => 'notify', 'transaction_id' => 'txn', 'amount' => ['total' => 600]]]]
            : ['trade_status' => 'TRADE_SUCCESS', 'app_id' => $id, 'out_trade_no' => 'notify',
                'trade_no' => 'txn', 'total_amount' => '6.00'];
        $responses = [$payload('wrong'), $payload('client'), $payload('client')];
        if ($provider === 'wechat') {
            $wrongMerchant = $payload('client');
            $wrongMerchant['resource']['ciphertext']['mchid'] = '999';
            array_unshift($responses, $wrongMerchant);
        }
        $client->shouldReceive('callback')->andReturn(...$responses);
        $client->shouldReceive('success')->times($provider === 'wechat' ? 4 : 2)->andReturn('success');
        $url = "/api/payment/$provider/101/notify";
        Log::spy();
        if ($provider === 'wechat') {
            $this->post($url)->assertOk();
            $this->assertDatabaseHas('member_orders', ['pay_status' => 'paid', 'trade_no' => 'txn']);
            Log::shouldHaveReceived('error')->with('微信通知商户或应用不匹配', [
                'payment_id' => '101', 'order_no' => 'notify', 'expected_app_id' => 'client',
                'actual_app_id' => 'client', 'expected_mch_id' => '123', 'actual_mch_id' => '999',
            ])->once();
            $this->post($url)->assertOk();
            Log::shouldHaveReceived('error')->with('微信通知商户或应用不匹配', [
                'payment_id' => '101', 'order_no' => 'notify', 'expected_app_id' => 'client',
                'actual_app_id' => 'wrong', 'expected_mch_id' => '123', 'actual_mch_id' => '123',
            ])->once();
        }
        $this->post($url)->assertOk()->assertSee('success');
        if ($provider === 'alipay') {
            Log::shouldHaveReceived('error')->with('支付宝通知应用不匹配', [
                'payment_id' => '101', 'order_no' => 'notify',
                'expected_app_id' => 'client', 'actual_app_id' => 'wrong',
            ])->once();
        }
        $this->assertDatabaseHas('member_orders', ['pay_status' => 'paid', 'pay_price' => 6, 'trade_no' => 'txn']);
        $expiry = User::find(7)->overdue_time;
        $this->post($url)->assertOk();
        $this->assertSame($expiry, User::find(7)->overdue_time);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[TestWith([null])]
    #[TestWith(['android'])]
    #[TestWith(['hongmeng'])]
    public function test_payment_request_uses_the_selected_merchant(?string $platform): void
    {
        (require database_path('migrations/2026_12_24_000001_add_platform_to_member_orders.php'))->up();
        Schema::table('app_payments', fn (Blueprint $table) => $table->string('platform')->default('all'));
        Schema::create('system_payments', function (Blueprint $table) {
            $table->id();
            $table->string('mch_id');
        });
        DB::table('system_payments')->insert(['mch_id' => '123']);
        DB::table('member_orders')->insert([
            'app_id' => 501, 'platform' => $platform ? ($platform === 'android' ? 'hongmeng' : 'android') : null,
            'user_id' => 7, 'order_no' => 'request',
            'member_price' => 6, 'member_type' => 'month', 'quantity' => 1,
        ]);
        foreach (['123', '456'] as $id) {
            DB::table('app_payments')->insert([
                'app_id' => 501, 'platform' => $platform ?? 'all', 'pay_channel' => 'alipay', 'pay_type' => 'app',
                'mch_id' => $id, 'status' => true, 'pay_app_id' => 'client'.$id,
                'support_version' => $id === '456' ? '5.0' : null,
            ]);
        }
        $pay = \Mockery::mock('alias:Yansongda\Pay\Pay');
        $client = \Mockery::mock('alias:Yansongda\Pay\Provider\Alipay');
        $client->shouldReceive('app')->once()->withArgs(fn ($params) => (float) $params['total_amount'] === 6.0)->andReturn(new \GuzzleHttp\Psr7\Response(200, [], 'signed'));
        $pay->shouldReceive('alipay')->once()
            ->withArgs(fn ($config) => $config['alipay']['default']['app_id'] === 'client123')->andReturn($client);
        $params = ['order_no' => 'request', 'order_type' => 'member', 'pay_channel' => 'alipay', 'pay_type' => 'app'];
        if ($platform) {
            $this->appHeaders['Platform'] = $platform;
            DB::table('member_products')->where('id', 11)->update(['price' => 7]);
            // 跨端商品现价为 7，仍按原订单 6 元付款。
            DB::table('app_payments')->where('mch_id', '123')->update(['status' => false]);
            $this->postJson('/api/payment/order', $params, $this->appHeaders)->assertJsonMissingPath('data.pay_string');
            $this->assertDatabaseHas('member_orders', ['pay_type' => null]);
            DB::table('app_payments')->where('mch_id', '123')->update(['status' => true]);
        }
        $this->postJson('/api/payment/channels', [], $this->appHeaders)
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.pay_app_id', 'client123')
            ->assertJsonMissingPath('data.0.app_secret');
        $this->postJson('/api/payment/order', $params, $this->appHeaders)->assertJsonPath('data.pay_string', 'signed');
        $this->assertDatabaseHas('member_orders', ['mch_id' => '123', 'pay_source' => 'app']);
        app(PaymentService::class)->paySuccessful('request', 'txn', 6, [
            'business_app_id' => 501, 'pay_channel' => 'alipay', 'pay_type' => 'app', 'mch_id' => '123',
        ]);
        $this->assertDatabaseHas('member_orders', ['pay_status' => 'paid', 'mch_id' => '123',
            'platform' => $platform ? ($platform === 'android' ? 'hongmeng' : 'android') : null]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_switching_merchants_settles_only_the_first_successful_notification(bool $originalFirst): void
    {
        DB::table('member_orders')->insert([
            'app_id' => 501, 'user_id' => 7, 'order_no' => 'race', 'member_price' => 6,
            'member_type' => 'month', 'quantity' => 1,
        ]);
        $stale = MemberOrder::firstOrFail();
        DB::enableQueryLog();
        $stale->startPayment('alipay', 'app', '123');
        $this->assertCount(1, DB::getQueryLog());
        $this->assertStringStartsWith('update', strtolower(DB::getQueryLog()[0]['query']));
        $pending = MemberOrder::firstOrFail();
        DB::flushQueryLog();
        $pending->startPayment('alipay', 'app', '123');
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
        // 即使读取订单时尚未选择商户，待支付期间也允许切换到其他渠道。
        $stale->startPayment('wechat', 'h5', '456');
        $this->assertDatabaseHas('member_orders', ['mch_id' => '456', 'pay_source' => 'h5']);
        $pending->refresh();
        $a = ['business_app_id' => 501, 'pay_channel' => 'alipay', 'pay_type' => 'app', 'mch_id' => '123'];
        $b = ['business_app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'h5', 'mch_id' => '456'];
        if (!$originalFirst) {
            [$a, $b] = [$b, $a];
        }
        $service = app(PaymentService::class);
        Log::spy();
        $service->paySuccessful('race', 'txn', 6, $a);
        $expiry = User::find(7)->overdue_time;
        $service->paySuccessful('race', 'txn', 6, $a);
        try {
            $service->paySuccessful('race', 'txn2', 6, $b);
            $this->fail('第二笔成功流水须告警');
        } catch (\App\Exceptions\ApiException $e) {
            Log::shouldHaveReceived('critical')->once()->with('同一订单收到不同支付流水', \Mockery::type('array'));
            $this->assertSame($expiry, User::find(7)->overdue_time);
        }
        try {
            $pending->startPayment('alipay', 'h5', '123');
            $this->fail('不能覆盖回调结果');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertDatabaseHas('member_orders', ['trade_no' => 'txn', 'mch_id' => $a['mch_id'], 'pay_status' => 'paid', 'pay_source' => $a['pay_type']]);
        }
    }

    public function test_mini_prepay_only_reuses_a_merchant_selected_for_mini(): void
    {
        foreach (['123', '456'] as $merchant) {
            DB::table('app_payments')->insert([
                'app_id' => 501, 'pay_channel' => 'wechat', 'pay_type' => 'mini',
                'mch_id' => $merchant, 'pay_app_id' => 'wx'.$merchant, 'status' => true,
            ]);
        }
        $order = new MemberOrder(['app_id' => 501, 'mch_id' => '789', 'pay_type' => 'alipay', 'pay_source' => 'app']);
        $this->assertSame('456', AppPayment::miniPrepayChannel($order)->mch_id);
        $order->pay_type = 'wechat';
        $order->pay_source = 'mini';
        $order->mch_id = '123';
        $this->assertSame('123', AppPayment::miniPrepayChannel($order)->mch_id);
    }

    public function test_wechat_contacts_rotate_independently_of_payment_channels(): void
    {
        (require database_path('migrations/2026_10_07_173700_create_app_pay_contacts_table.php'))->up();
        // 不提供支付通道表，确保联系人支付不会查询它。
        Schema::drop('app_payments');
        foreach ([1, 2, 3, 4] as $id) {
            DB::table('app_pay_contacts')->insert([
                'id' => $id, 'name' => "客服$id", 'image' => "qr$id", 'is_enable' => $id !== 1,
            ]);
            DB::table('app_pay_contact_apps')->insert(['contact_id' => $id, 'app_id' => $id === 2 ? 502 : 501]);
        }
        DB::table('member_orders')->insert([
            'app_id' => 501, 'user_id' => 7, 'order_no' => 'contact', 'member_price' => 6, 'mch_id' => '123',
        ]);
        $params = ['order_no' => 'contact', 'order_type' => 'member', 'pay_channel' => 'wechat', 'pay_type' => 'contact'];
        foreach ([3, 4, 3] as $id) {
            $this->postJson('/api/payment/order', $params, $this->appHeaders)
                ->assertJsonPath('status', 200)->assertJsonPath('data.name', "客服$id")
                ->assertJsonPath('data.image', "qr$id")->assertJsonPath('data.order_no', 'contact');
        }
        $this->assertDatabaseHas('member_orders', ['pay_source' => 'contact', 'mch_id' => '0', 'pay_status' => 'unpaid']);
        $this->assertDatabaseHas('app_pay_contact_apps', ['contact_id' => 3, 'assign_count' => 2]);
        DB::table('app_pay_contacts')->whereIn('id', [3, 4])->update(['is_enable' => 0]);
        $this->postJson('/api/payment/order', $params, $this->appHeaders)
            ->assertJsonPath('msg', '暂无可用的微信联系人')->assertJsonPath('data', null);
    }

    private function migrateVirtualPayments(): void
    {
        (require database_path('migrations/2026_12_09_000001_create_wechat_virtual_orders_table.php'))->up();
        DB::table('member_products')->where('id', 10)->update(['wechat_virtual_product_id' => 'member_quarter']);
        DB::table('member_products')->where('id', 11)->update(['wechat_virtual_product_id' => 'member_month']);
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

    private function push(
        array $message,
        string $appId = self::APP_ID,
        ?string $signature = null,
        string $routeAppId = self::APP_ID,
        string $token = self::PUSH_TOKEN
    )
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
        $parts = [$token, '1234', 'nonce', $encrypted];
        sort($parts, SORT_STRING);
        $url = self::ROOT . 'notify/' . $routeAppId . '?timestamp=1234&nonce=nonce&msg_signature='
            . ($signature ?? sha1(implode($parts)));

        return $this->postJson($url, ['Encrypt' => $encrypted]);
    }

    private function createMemberTables(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id');
            $table->boolean('is_del')->default(false);
            $table->string('status')->default('1');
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
