<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->string('gromore_app_id')->default('')->after('pangolin_app_key')->comment('GroMore 应用 ID');
            $table->string('gromore_app_key')->default('')->after('gromore_app_id')->comment('GroMore appKey');
        });
    }

    public function down(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->dropColumn(['gromore_app_id', 'gromore_app_key']);
        });
    }
};
