<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('app_merge_batches')) {
            Schema::create('app_merge_batches', function (Blueprint $t) {
                $t->id();
                $t->unsignedInteger('source_app_id');
                $t->unsignedInteger('target_app_id');
                $t->string('state', 20);
                $t->string('digest', 64)->nullable();
                $t->timestamps();
                $t->index(['source_app_id', 'state']);
            });
        }
        if (!Schema::hasColumn('app_merge_batches', 'before_digest')) {
            Schema::table('app_merge_batches', fn (Blueprint $t) => $t->string('before_digest', 64)->nullable());
        }
        if (!Schema::hasTable('app_merge_users')) {
            Schema::create('app_merge_users', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('batch_id');
                $t->unsignedBigInteger('source_user_id');
                $t->unsignedBigInteger('target_user_id')->index();
                $t->unique(['batch_id', 'source_user_id']);
            });
        }
        if (!Schema::hasTable('app_merge_changes')) {
            Schema::create('app_merge_changes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('batch_id')->index();
                $t->string('table_name', 64);
                $t->unsignedBigInteger('record_id');
                $t->longText('before_encrypted')->nullable();
                $t->string('after_hash', 64);
            });
        }
        if (!Schema::hasColumn('app_payments', 'platform')) {
            Schema::table('app_payments', fn (Blueprint $t) => $t->string('platform', 32)->default('all'));
        }
        if (!Schema::hasColumn('member_orders', 'source_app_id')) {
            Schema::table('member_orders', fn (Blueprint $t) => $t->unsignedInteger('source_app_id')->nullable());
        }
    }

    public function down(): void
    {
        throw new RuntimeException('请先按批次恢复应用，保留审计记录与支付来源。');
    }
};
