<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('app_payments', 'support_version')) {
                $table->string('support_version', 32)->nullable()->after('sort')->comment('最低支持版本，空表示不限制');
            }
        });
    }

    public function down(): void
    {
        Schema::table('app_payments', function (Blueprint $table) {
            if (Schema::hasColumn('app_payments', 'support_version')) {
                $table->dropColumn('support_version');
            }
        });
    }
};
