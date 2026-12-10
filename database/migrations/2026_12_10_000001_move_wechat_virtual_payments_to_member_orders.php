<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('member_products', 'wechat_virtual_entitlement')) {
            Schema::table('member_products', function (Blueprint $table) {
                $table->string('wechat_virtual_product_id', 128)->nullable();
                $table->string('wechat_virtual_entitlement', 128)->nullable();
            });
        }

        if (!Schema::hasColumn('member_orders', 'wechat_virtual_next_check_at')) {
            Schema::table('member_orders', function (Blueprint $table) {
                $table->uuid('wechat_virtual_request_id')->nullable();
                $table->string('wechat_virtual_mini_app_id', 32)->nullable();
                $table->string('wechat_virtual_offer_id', 32)->nullable();
                $table->unsignedTinyInteger('wechat_virtual_env')->nullable();
                $table->string('wechat_virtual_openid', 64)->nullable();
                $table->string('wechat_virtual_product_id', 128)->nullable();
                $table->string('wechat_virtual_entitlement', 128)->nullable();
                $table->timestamp('wechat_virtual_signed_at')->nullable();
                $table->timestamp('wechat_virtual_next_check_at')->nullable()->index('member_order_virtual_check');

                $table->unique(['app_id', 'user_id', 'wechat_virtual_request_id'], 'member_order_virtual_request');
                $table->index(['app_id', 'user_id', 'wechat_virtual_env', 'pay_status'], 'member_order_virtual_entitlements');
            });
        }

        DB::transaction(function () {
            foreach (config('wechat_virtual_pay.apps', []) as $appId => $app) {
                foreach ($app['products'] ?? [] as $productId => $product) {
                    if (!empty($product['product_id'])) {
                        DB::table('member_products')->where(['id' => $productId, 'app_id' => $appId])
                            ->whereNull('wechat_virtual_product_id')->update([
                                'wechat_virtual_product_id' => $product['product_id'],
                                'wechat_virtual_entitlement' => ($product['kind'] ?? null) === 'light_pack' ? ($product['entitlement'] ?? null) : null,
                            ]);
                    }
                }
            }

            if (Schema::hasTable('wechat_virtual_orders')) {
                DB::table('wechat_virtual_orders')->chunkById(500, function ($orders) {
                    foreach ($orders as $order) {
                        $this->moveOrder($order);
                    }
                });
            }
        });
    }

    private function moveOrder(object $order): void
    {
        $payment = [
            'pay_type' => 'wechat',
            'pay_source' => 'mini_virtual',
            'wechat_virtual_request_id' => $order->request_id,
            'wechat_virtual_mini_app_id' => $order->mini_app_id,
            'wechat_virtual_offer_id' => $order->offer_id,
            'wechat_virtual_env' => $order->env,
            'wechat_virtual_openid' => $order->openid,
            'wechat_virtual_product_id' => $order->wechat_product_id,
            'wechat_virtual_entitlement' => $order->entitlement,
            'wechat_virtual_signed_at' => $order->signed_at,
            'wechat_virtual_next_check_at' => $order->next_check_at,
        ];
        $existing = DB::table('member_orders')->where('order_no', $order->order_no)->first();
        if ($existing) {
            if ((int) $existing->app_id !== (int) $order->app_id || (int) $existing->user_id !== (int) $order->user_id
                || (int) $existing->product_id !== (int) $order->product_id || $existing->pay_source !== 'mini_virtual') {
                throw new \RuntimeException('Conflicting member order: ' . $order->order_no);
            }
            if ($existing->wechat_virtual_request_id === null) {
                DB::table('member_orders')->where('id', $existing->id)->update($payment);
            }

            return;
        }

        $snapshot = json_decode($order->member_order ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $snapshot = array_intersect_key($snapshot, array_flip([
            'type', 'member_type', 'quantity', 'market_channel', 'version', 'ip', 'region', 'is_permanent',
        ]));
        $paid = $order->status === 'paid';
        if ($paid) {
            $payment['mch_id'] = $order->offer_id;
        }
        DB::table('member_orders')->insert($payment + $snapshot + [
            'order_no' => $order->order_no,
            'app_id' => $order->app_id,
            'user_id' => $order->user_id,
            'product_id' => $order->product_id,
            'product_name' => $order->product_name,
            'product_price' => $order->amount / 100,
            'member_price' => $order->amount / 100,
            'type' => 1,
            'member_type' => '',
            'quantity' => 0,
            'currency' => 'CNY',
            'pay_status' => match ($order->status) {
                'paid' => 'paid',
                'closed' => 'closed',
                default => 'unpaid',
            },
            'paid' => $paid,
            'member_status' => $paid && $order->entitlement === null ? 'active' : 'not_ordered',
            'trade_no' => $order->transaction_id ?? ($paid ? $order->order_no : ''),
            'pay_price' => $order->paid_amount / 100,
            'pay_time' => $order->paid_at ? \Illuminate\Support\Carbon::parse($order->paid_at)->timestamp : 0,
            'created_at' => $order->created_at,
            'updated_at' => $order->updated_at,
        ]);
    }

    public function down(): void
    {
        throw new \RuntimeException('Virtual payments are stored in member_orders. Restore the pre-migration backup to roll back.');
    }
};
