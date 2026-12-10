<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            $table->text('virtual_config')->nullable();
        });

        Schema::table('member_products', function (Blueprint $table) {
            $table->string('wechat_virtual_product_id', 128)->nullable();
        });

        Schema::create('wechat_virtual_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_order_id')->unique();
            $table->uuid('request_id')->nullable()->index();
            $table->string('wechat_product_id', 128);
            $table->unsignedTinyInteger('env');
            $table->string('openid', 64)->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('next_check_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wechat_virtual_orders');
        Schema::table('member_products', function (Blueprint $table) {
            $table->dropColumn('wechat_virtual_product_id');
        });
        Schema::table('app_payments', function (Blueprint $table) {
            $table->dropColumn('virtual_config');
        });
    }
};
