<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('remittance_order_history_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('remittance_orders')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('state_code', 8)->nullable();
            $table->uuid('request_id')->nullable();
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operator_name')->nullable();
            $table->text('note')->nullable();
            $table->timestamp('created_at');
            $table->unique(['order_id', 'request_id'], 'remit_order_history_request');
            $table->index(['order_id', 'kind', 'id'], 'remit_order_history_kind');
        });
    }

    public function down(): void
    {
        if (DB::table('remittance_order_history_entries')->exists()) {
            throw new RuntimeException('存在订单资金事件或备注，不能无损回退此迁移。');
        }

        Schema::dropIfExists('remittance_order_history_entries');
    }
};
