<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Повідомлення, яке працівник написав боту «АІ-помічник БТВ» (in) або відповідь бота (out). Для майбутнього ШІ-відповідача. */
class TelegramBotMessage extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'chat_id', 'direction', 'kind', 'text', 'telegram_message_id', 'payload'];

    protected $casts = ['payload' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
