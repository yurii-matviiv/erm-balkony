<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Журнал відправок звітів у Telegram: кому, за який запланований час, чи дійшло. */
class TelegramReportSend extends Model
{
    protected $fillable = ['telegram_report_id', 'user_id', 'slot_at', 'kind', 'status', 'error'];

    protected $casts = ['slot_at' => 'datetime'];

    public function report(): BelongsTo
    {
        return $this->belongsTo(TelegramReport::class, 'telegram_report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
