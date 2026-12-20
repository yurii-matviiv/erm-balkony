<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Причина скасування заявки (таблиця lead_cancellations, та сама назва й колонки, що в старій CRM).
 * client_days — за скільки днів клієнт хотів виконання (для причини «Не влаштували терміни»).
 */
#[Fillable(['legacy_id', 'lead_id', 'reason', 'competitor_cost', 'competitor_name', 'user_id', 'client_days'])]
class LeadCancellation extends Model
{
    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'competitor_cost' => 'integer',
            'client_days' => 'integer',
        ];
    }

    /**
     * Причини: код (пишеться в базу) => підпис. Ті самі коди, що в старій CRM (app/Models/LeadCancellation.php).
     *
     * @return array<string, string>
     */
    public static function reasonOptions(): array
    {
        return [
            'more_expensive' => 'Дорожче, ніж в іншої компанії',
            'terms' => 'Не влаштували терміни',
            'product' => 'Не влаштував продукт чи профіль',
            'no_crew' => 'Немає вільної монтажної бригади',
            'no_answer' => 'Недодзвін (3 дзвінки та 2 повідомлення)',
            'other' => 'Інше',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reasonLabel(): string
    {
        return self::reasonOptions()[$this->reason] ?? (string) $this->reason;
    }
}
