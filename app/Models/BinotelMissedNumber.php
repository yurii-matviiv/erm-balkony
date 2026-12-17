<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Номер, по якому лишився пропущений дзвінок без розмови (від MISSED_CALLS_MIN_TALK_SECONDS, 60 с).
 * Один рядок на номер; перераховує calls:missed-sync з binotel_calls. Див. docs/modules/missed-calls.md.
 */
class BinotelMissedNumber extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_missed_at' => 'datetime',
            'last_event_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }
}
