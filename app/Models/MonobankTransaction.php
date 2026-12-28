<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Операція з виписки Monobank. Суми в копійках, час в UTC. */
class MonobankTransaction extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'occurred_at' => 'datetime',
        'amount' => 'integer',
        'balance' => 'integer',
        'hold' => 'boolean',
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(MonobankAccount::class, 'monobank_account_id');
    }
}
