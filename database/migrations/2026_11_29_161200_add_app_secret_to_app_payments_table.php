<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('app_payments', 'app_secret')) {
                $table->string('app_secret', 64)->nullable()->after('pay_app_id')->comment('小程序 AppSecret，code 换 openid');
            }
        });
    }

    public function down(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (Schema::hasColumn('app_payments', 'app_secret')) {
                $table->dropColumn('app_secret');
            }
        });
    }
};
