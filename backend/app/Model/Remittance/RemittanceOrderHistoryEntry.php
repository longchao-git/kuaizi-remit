<?php

namespace App\Model\Remittance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $kind
 * @property string|null $state_code
 * @property int|null $operator_id
 * @property string|null $operator_name
 * @property string|null $note
 * @property Carbon $created_at
 */
#[Fillable(['order_id', 'kind', 'state_code', 'request_id', 'operator_id', 'operator_name', 'note', 'created_at'])]
final class RemittanceOrderHistoryEntry extends Model
{
    public $timestamps = false;

    protected $casts = ['operator_id' => 'integer', 'created_at' => 'datetime'];
}
