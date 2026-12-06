<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Звіт у Telegram: тип (ReportRegistry), кому (посади і/або люди), коли (times у timezone).
 * Розсилає ReportDispatcher (команда reports:dispatch щохвилини). docs/modules/telegram-reports.md
 */
class TelegramReport extends Model
{
    protected $fillable = ['name', 'type', 'enabled', 'times', 'timezone', 'options'];

    protected $casts = [
        'enabled' => 'boolean',
        'times' => 'array',
        'options' => 'array',
    ];

    public function positions(): BelongsToMany
    {
        return $this->belongsToMany(Position::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function sends(): HasMany
    {
        return $this->hasMany(TelegramReportSend::class);
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return $this->options[$key] ?? $default;
    }

    /** Усі одержувачі: активні користувачі з вибраних посад плюс вибрані окремо (підключені до бота чи ні). */
    public function recipients(): Collection
    {
        $positionIds = $this->positions()->pluck('positions.id');
        $userIds = $this->users()->pluck('users.id');

        return User::query()
            ->where('is_active', true)
            ->where(fn (Builder $q) => $q
                ->whereIn('id', $userIds)
                ->orWhereHas('positions', fn (Builder $p) => $p->whereIn('positions.id', $positionIds)))
            ->orderBy('name')
            ->get();
    }
}
