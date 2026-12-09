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
            $table->string('relationship', 2)->nullable();
            $table->index(['member_id', 'payout_method', 'relationship'], 'payout_drafts_owner_method_relationship');
        });
    }

    public function down(): void
    {
        if (DB::table('member_payout_account_drafts')->whereNotNull('relationship')->exists()) {
            throw new RuntimeException('已有保存的本人银行卡，不能无损回退。');
        }

        Schema::table('member_payout_account_drafts', function (Blueprint $table): void {
            $table->dropIndex('payout_drafts_owner_method_relationship');
            $table->dropColumn('relationship');
        });
    }
};
