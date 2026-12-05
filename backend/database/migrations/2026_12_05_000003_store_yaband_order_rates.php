<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->json('provider_rates')->nullable());
    }

    public function down(): void
    {
        if (DB::table('remittance_orders')->whereNotNull('provider_rates')->exists()) {
            throw new RuntimeException('存在已保存的雅本汇率，不能无损回退此迁移。');
        }
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->dropColumn('provider_rates'));
    }
};
