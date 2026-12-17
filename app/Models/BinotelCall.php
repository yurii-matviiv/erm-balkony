<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Один дзвінок Binotel (вхідний або вихідний), для історії по номеру. Заповнює calls:missed-sync. */
class BinotelCall extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime'];
    }

    /** Підпис результату дзвінка з урахуванням напрямку. */
    public static function resultLabel(string $direction, string $disposition): string
    {
        if ($direction === 'out') {
            return match ($disposition) {
                'ANSWER' => 'Додзвонились',
                'NOANSWER' => 'Не відповіли',
                'CANCEL' => 'Скинули до відповіді',
                'BUSY' => 'Було зайнято',
                default => $disposition,
            };
        }

        return match ($disposition) {
            'ANSWER' => 'Прийнятий',
            'CANCEL' => 'Клієнт скинув слухавку',
            'NOANSWER' => 'Ніхто не відповів',
            'VM' => 'Автовідповідач',
            'VM-SUCCESS' => 'Голосова пошта',
            'BUSY' => 'Було зайнято',
            default => $disposition,
        };
    }

    /** Тривалість розмови «м:сс» (порожньо, якщо розмови не було). */
    public static function durationLabel(int $seconds): string
    {
        return $seconds > 0 ? sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) : '—';
    }
}
