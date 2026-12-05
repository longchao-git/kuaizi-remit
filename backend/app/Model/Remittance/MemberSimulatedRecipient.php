<?php

namespace App\Model\Remittance;

use Illuminate\Database\Eloquent\Model;

/** 用户的模拟收款资料，姓名和账号尾号加密存储。 */
final class MemberSimulatedRecipient extends Model
{
    protected $table = 'member_simulated_recipients';

    protected $primaryKey = 'reference';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array'];
    }
}
