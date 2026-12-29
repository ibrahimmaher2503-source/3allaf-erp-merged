<?php

declare(strict_types=1);

namespace App\Modules\Retail\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PosOpenOrderCharge extends Model
{
    protected $fillable = ['pos_open_order_id', 'line_position', 'charge_type', 'amount', 'notes'];

    protected $casts = ['amount' => 'decimal:2'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOpenOrder::class, 'pos_open_order_id');
    }
}
