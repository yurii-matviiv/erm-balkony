<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Підключення Monobank одного ФОПа. Без ключа (token) нічого не завантажується. */
class MonobankAccount extends Model
{
    protected $fillable = ['user_id', 'display_name', 'edrpou', 'token', 'is_active'];

    protected $hidden = ['token'];

    protected $casts = [
        'token' => 'encrypted',
        'is_active' => 'boolean',
        'accounts' => 'array',
        'bank_accounts' => 'array',
        'info_synced_at' => 'datetime',
        'requested_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Новий ключ — рахунки та стан завантаження читаються заново.
        static::updating(function (self $account): void {
            if ($account->isDirty('token')) {
                $account->forceFill(['accounts' => null, 'client_name' => null, 'bank_accounts' => null, 'info_synced_at' => null, 'requested_at' => null, 'last_error' => null]);
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(MonobankTransaction::class);
    }

    public function hasToken(): bool
    {
        return filled($this->getRawOriginal('token'));
    }

    public function statusLabel(): string
    {
        return match (true) {
            ! $this->hasToken() => 'Чекає ключ',
            ! $this->is_active => 'Вимкнено',
            filled($this->last_error) => 'Помилка',
            default => 'Підключено',
        };
    }

    public function statusColor(): string
    {
        return match ($this->statusLabel()) {
            'Підключено' => 'success',
            'Помилка' => 'danger',
            'Чекає ключ' => 'warning',
            default => 'gray',
        };
    }

    /** Усі рахунки власника ключа: «ФОП · UAH · UA…», щоб було видно, що саме підключено. */
    public function bankAccountLines(): array
    {
        return array_map(function (array $a): string {
            $type = match ($a['type']) {
                'fop' => 'ФОП',
                'black', 'white', 'platinum', 'iron', 'yellow' => 'Особиста картка',
                'eAid' => 'Картка єПідтримка',
                default => 'Інший ('.$a['type'].')',
            };
            $currency = [980 => 'UAH', 840 => 'USD', 978 => 'EUR'][$a['currency']] ?? (string) $a['currency'];

            return implode(' · ', array_filter([$type, $currency, $a['iban']]));
        }, $this->bank_accounts ?? []);
    }

    /** Сумарний залишок гривневих рахунків ФОП, грн; null — банк ще не відповідав. */
    public function balanceUah(): ?float
    {
        return filled($this->accounts) ? array_sum(array_column($this->accounts, 'balance')) / 100 : null;
    }

    /** Надходження або списання за останні N днів, грн. */
    public function turnoverUah(bool $income, int $days = 30): float
    {
        return abs((int) $this->transactions()
            ->where('occurred_at', '>=', now()->subDays($days))
            ->where('amount', $income ? '>' : '<', 0)
            ->sum('amount')) / 100;
    }
}
