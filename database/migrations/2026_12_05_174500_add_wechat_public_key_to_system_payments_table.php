<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('system_payments', 'wechat_public_key_id')) {
                $table->string('wechat_public_key_id', 64)->nullable()->after('mch_public_cert')->comment('微信支付公钥ID，PUB_KEY_ID_ 开头');
            }
            if (!Schema::hasColumn('system_payments', 'wechat_public_key')) {
                $table->string('wechat_public_key', 255)->nullable()->after('wechat_public_key_id')->comment('微信支付公钥文件路径，相对 storage');
            }
        });
    }

    public function down(): void
    {
        Schema::table('system_payments', function (Blueprint $table) {
            if (Schema::hasColumn('system_payments', 'wechat_public_key')) {
                $table->dropColumn('wechat_public_key');
            }
            if (Schema::hasColumn('system_payments', 'wechat_public_key_id')) {
                $table->dropColumn('wechat_public_key_id');
            }
        });
    }
};
