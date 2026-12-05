<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_simulated_recipients', function (Blueprint $table): void {
            $table->uuid('reference')->primary();
            $table->foreignId('member_id')->constrained('users');
            $table->string('channel_scope', 24);
            $table->string('payout_method', 10);
            $table->text('details');
            $table->uuid('revision');
            $table->timestamps();
            $table->index(['member_id', 'channel_scope', 'payout_method']);
        });
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->text('simulation_recipient')->nullable());
    }

    public function down(): void
    {
        if (DB::table('member_simulated_recipients')->exists() || DB::table('remittance_orders')->whereNotNull('simulation_recipient')->exists()) {
            throw new RuntimeException('存在模拟收款人或订单快照，不能无损回退此迁移。');
        }
        Schema::table('remittance_orders', fn (Blueprint $table) => $table->dropColumn('simulation_recipient'));
        Schema::dropIfExists('member_simulated_recipients');
    }
};
