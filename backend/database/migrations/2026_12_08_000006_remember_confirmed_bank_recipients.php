<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('member_payout_account_drafts', function (Blueprint $table): void {
            $table->uuid('confirmed_order_reference')->nullable();
            $table->string('recipient_fingerprint', 64)->nullable();
            $table->unique(['member_id', 'recipient_fingerprint'], 'payout_drafts_owner_recipient_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('member_payout_account_drafts')->whereNotNull('confirmed_order_reference')->exists()) {
            throw new RuntimeException('已有常用收款人，不能无损回退。');
        }

        Schema::table('member_payout_account_drafts', function (Blueprint $table): void {
            $table->dropUnique('payout_drafts_owner_recipient_unique');
            $table->dropColumn(['confirmed_order_reference', 'recipient_fingerprint']);
        });
    }
};
