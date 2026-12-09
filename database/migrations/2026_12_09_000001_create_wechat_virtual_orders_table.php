<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wechat_virtual_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('app_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('product_id');
            $table->uuid('request_id');
            $table->string('order_no', 32)->unique();
            $table->string('mini_app_id', 32);
            $table->string('offer_id', 32);
            $table->unsignedTinyInteger('env');
            $table->string('openid', 64)->nullable();
            $table->string('wechat_product_id', 128);
            $table->string('product_name', 64);
            $table->unsignedInteger('amount');
            $table->string('entitlement', 128)->nullable();
            $table->json('member_order')->nullable();
            $table->string('status', 12)->default('pending');
            $table->unsignedInteger('paid_amount')->nullable();
            $table->string('transaction_id', 64)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('next_check_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['app_id', 'user_id', 'request_id'], 'wechat_virtual_order_request');
            $table->index(['app_id', 'user_id', 'env', 'status'], 'wechat_virtual_user_entitlements');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wechat_virtual_orders');
    }
};
