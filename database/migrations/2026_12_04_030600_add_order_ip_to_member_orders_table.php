<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_orders', function (Blueprint $table) {
            $table->string('ip', 45)->default('')->comment('下单IP')->after('version');
            $table->string('region', 128)->default('')->comment('下单区域')->after('ip');
        });
    }

    public function down(): void
    {
        Schema::table('member_orders', function (Blueprint $table) {
            $table->dropColumn(['ip', 'region']);
        });
    }
};
