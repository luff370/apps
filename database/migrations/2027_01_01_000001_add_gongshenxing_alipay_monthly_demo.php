<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const APP_ID = 10060;
    private const PRODUCT = 'gsx_ali_month_demo';
    private const REMARK = '宫神星支付宝测试商品（迁移 20270101_000001）';

    public function up(): void
    {
        DB::transaction(function () {
            // 存在同名应用，限定文墨天机共用支付宝通道的宫神星业务应用。
            $app = DB::table('system_apps')
                ->where('id', self::APP_ID)
                ->where('name', '宫神星')
                ->where('is_del', 0)
                ->lockForUpdate()->first();
            if (!$app) {
                logger()->warning('跳过支付宝测试商品迁移：未找到宫神星应用 10060');
                return;
            }

            if (DB::table('member_products')->where('app_id', self::APP_ID)
                ->where('pay_product_id', self::PRODUCT)->exists()) {
                return;
            }

            $now = time();
            $product = [
                'app_id' => self::APP_ID,
                'name' => '连续包月（支付宝示例）',
                'pay_product_id' => self::PRODUCT,
                'platform' => 'android',
                'lang' => '',
                'filter_code' => '982',
                'serial_number' => '982',
                'ot_price' => '29.00',
                'price' => '9.90',
                'validity_type' => 'month',
                'validity' => 1,
                'give_type' => 'year',
                'give_validity' => 0,
                'is_subscribe' => 1,
                'pay_cycle' => 'month',
                'pay_cycle_val' => 1,
                'renewal_price' => '29.00',
                'grace_period_type' => 'day',
                'grace_period' => 0,
                'is_enable' => 0,
                'remark' => self::REMARK,
                'create_time' => $now,
                'update_time' => $now,
            ];
            if (Schema::hasColumn('member_products', 'buy_info')) {
                $product['buy_info'] = '首期9.90元，后每月自动续费29元';
            }
            DB::table('member_products')->insert($product);
        });
    }

    public function down(): void
    {
        // 保留手工创建、已编辑、已上架或已有交易记录的商品。
        DB::table('member_products')
            ->where('app_id', self::APP_ID)
            ->where('pay_product_id', self::PRODUCT)
            ->where('remark', self::REMARK)
            ->where('is_enable', 0)
            ->whereColumn('create_time', 'update_time')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('member_orders')
                ->whereColumn('member_orders.product_id', 'member_products.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('alipay_agreements')
                ->whereColumn('alipay_agreements.product_id', 'member_products.id'))
            ->delete();
    }
};
