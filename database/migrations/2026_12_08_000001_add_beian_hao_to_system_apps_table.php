<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->string('beian_hao', 64)->default('')->after('package_name')->comment('备案号');
        });
    }

    public function down(): void
    {
        Schema::table('system_apps', function (Blueprint $table) {
            $table->dropColumn('beian_hao');
        });
    }
};
