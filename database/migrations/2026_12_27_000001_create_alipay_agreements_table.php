<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_payments', function (Blueprint $table) {
            $table->string('alipay_sign_scene', 64)->nullable()->after('mch_root_cert');
        });

        Schema::create('alipay_agreements', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id')->index();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('product_id')->default(0);
            $table->unsignedInteger('payment_id')->default(0);
            $table->string('alipay_app_id', 32)->index();
            $table->string('first_order_no', 64)->index();
            $table->string('renew_order_no', 64)->nullable()->index();
            $table->string('last_advanced_order_no', 64)->nullable();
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
