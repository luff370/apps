<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_feedback', function (Blueprint $table) {
            $table->string('recover_content', 500)->default('')->comment('回复内容')->change();
        });

        Schema::table('user_notice', function (Blueprint $table) {
            $table->string('content', 500)->comment('消息内容')->change();
        });
    }

    public function down(): void
    {
        Schema::table('user_feedback', function (Blueprint $table) {
            $table->string('recover_content')->default('')->comment('回复内容')->change();
        });

        Schema::table('user_notice', function (Blueprint $table) {
            $table->string('content')->comment('消息内容')->change();
        });
    }
};
