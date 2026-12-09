<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('remittance_reconciliation_lines', fn (Blueprint $table) => $table->json('financial_details')->nullable());
    }

    public function down(): void
    {
        if (DB::table('remittance_reconciliation_lines')->whereNotNull('financial_details')->exists()) {
            throw new RuntimeException('存在已导入的财务明细，不能无损回退此迁移。');
        }

        Schema::table('remittance_reconciliation_lines', fn (Blueprint $table) => $table->dropColumn('financial_details'));
    }
};
