<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('app_payments', 'mini_original_id')) {
                $table->string('mini_original_id', 32)->nullable()->after('app_secret')->comment('小程序原始ID，gh_ 开头，App 用来拉起小程序');
            }
        });
    }

    public function down(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (Schema::hasColumn('app_payments', 'mini_original_id')) {
                $table->dropColumn('mini_original_id');
            }
        });
    }
};
