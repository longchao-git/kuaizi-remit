<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits the table creation before adding the indexes.
        if (! Schema::hasTable('member_simulated_recipients')) {
            Schema::create('member_simulated_recipients', function (Blueprint $table): void {
                $table->uuid('reference')->primary();
                $table->foreignId('member_id')->constrained('users');
                $table->string('channel_scope', 24);
                $table->string('payout_method', 10);
                $table->text('details');
                $table->uuid('revision');
                $table->timestamps();
            });
        }

        $columns = ['member_id', 'channel_scope', 'payout_method'];
        if (! Schema::hasIndex('member_simulated_recipients', $columns)) {
            Schema::table('member_simulated_recipients', fn (Blueprint $table) => $table->index($columns, 'sim_recipients_member_scope_method_idx'));
        }

        if (! Schema::hasColumn('remittance_orders', 'simulation_recipient')) {
            Schema::table('remittance_orders', fn (Blueprint $table) => $table->text('simulation_recipient')->nullable());
        }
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
