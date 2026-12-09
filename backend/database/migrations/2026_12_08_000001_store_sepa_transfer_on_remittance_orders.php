<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->text('sepa_transfer')->nullable());
    }

    public function down(): void
    {
        if (DB::table('remittance_orders')->whereNotNull('sepa_transfer')->exists()) {
            throw new RuntimeException('存在已保存的 SEPA 转账资料，不能无损回退此迁移。');
        }
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->dropColumn('sepa_transfer'));
    }
};
