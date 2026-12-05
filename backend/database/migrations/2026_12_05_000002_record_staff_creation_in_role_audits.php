<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_role_audits', fn (Blueprint $table) => $table->boolean('created_staff')->default(false));
    }

    public function down(): void
    {
        if (DB::table('platform_role_audits')->where('created_staff', true)->exists()) {
            throw new RuntimeException('存在员工创建审计，不能无损回退此迁移。');
        }
        Schema::table('platform_role_audits', fn (Blueprint $table) => $table->dropColumn('created_staff'));
    }
};
