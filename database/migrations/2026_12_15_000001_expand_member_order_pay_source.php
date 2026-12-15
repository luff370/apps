<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        $column = collect(Schema::getColumns('member_orders'))->firstWhere('name', 'pay_source');
        if (!preg_match('/^(var)?char\((\d+)\)$/', $column['type'] ?? '', $matches) || (int) $matches[2] >= 32) {
            return;
        }

        Schema::table('member_orders', function (Blueprint $table) use ($column) {
            $definition = $column['type_name'] === 'char'
                ? $table->char('pay_source', 32)
                : $table->string('pay_source', 32);

            $definition->nullable($column['nullable'])
                ->default($column['default'])
                ->collation($column['collation'])
                ->comment($column['comment'])
                ->change();
        });
    }

    public function down(): void
    {
        // Keep room for payment sources already stored by newer versions.
    }
};
