<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_payments', function (Blueprint $table) {
            // 商家扣款场景码。为空时下单使用 INDUSTRY|DEFAULT_SCENE。
            $table->string('alipay_sign_scene', 64)->nullable()->after('mch_root_cert');
        });

        Schema::create('alipay_agreements', function (Blueprint $table) {
            $table->id();
            // app_id 是业务应用 ID，alipay_app_id 是支付宝 AppID，两者不是同一个值。
            $table->unsignedInteger('app_id')->index();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('product_id')->default(0);
            $table->unsignedInteger('payment_id')->default(0);
            $table->string('alipay_app_id', 32)->index();
            $table->string('first_order_no', 64)->index();
            $table->string('renew_order_no', 64)->nullable()->index();
            // 记录已经推进过下次扣款日的订单，避免支付通知重复到达时多加一个周期。
            $table->string('last_advanced_order_no', 64)->nullable();
            // external_agreement_no 由本系统生成；agreement_no 在签约成功通知里返回。
            $table->string('external_agreement_no', 32)->unique();
            $table->string('agreement_no', 64)->nullable()->unique();
            $table->string('sign_scene', 64)->default('INDUSTRY|DEFAULT_SCENE');
            $table->string('period_type', 8);
            $table->unsignedInteger('period');
            $table->decimal('single_amount', 10, 2);
            $table->decimal('renewal_amount', 10, 2);
            $table->string('status', 16)->default('pending')->index();
            $table->string('alipay_user_id', 64)->nullable();
            $table->date('next_deduct_date')->nullable()->index();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('unsigned_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alipay_agreements');
        Schema::table('system_payments', function (Blueprint $table) {
            $table->dropColumn('alipay_sign_scene');
        });
    }
};
