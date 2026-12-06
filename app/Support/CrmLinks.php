<?php

namespace App\Support;

/**
 * Посилання на заявку/замовлення для повідомлень АІ-помічника. Поки менеджери працюють у старій CRM, ведемо туди
 * (рішення власника 06.12.2026): /enquiry/{legacy_id} і /order/{legacy_id}. Після переходу на нову ERM — змінити тут.
 */
class CrmLinks
{
    public static function lead(int $legacyId): string
    {
        return self::base().'/enquiry/'.$legacyId;
    }

    public static function order(int $legacyId): string
    {
        return self::base().'/order/'.$legacyId;
    }

    private static function base(): string
    {
        return rtrim((string) config('telegram.legacy_crm_url'), '/');
    }
}
