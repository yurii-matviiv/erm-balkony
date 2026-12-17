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

    /**
     * Посилання «одразу поставити нагадування» для заявки.
     *
     * СТАРА CRM (зараз): нагадування створюється у вікні «Нове нагадування» (#addReminderModal) на сторінці заявки
     * app/Views/Enquiry/enquiry.php; збереження: POST /manager/add-reminder (JSON, користувач із сесії), тож
     * звичайним посиланням створити його не можна. Посилання відкриває сторінку заявки з параметром ?add_reminder=1:
     * щоб вікно відкривалось саме, у старій CRM треба один раз додати в enquiry.php невеликий скрипт, що за цим
     * параметром натискає кнопку #addReminderButton (змінює власник). Поки скрипта нема, параметр ігнорується і
     * менеджер просто потрапляє в заявку (на ній без нагадувань кнопка сама блимає).
     *
     * НОВА ERM (після переходу): заміни тіло на адресу картки заявки в панелі менеджера (/manager/leads/{id}/edit,
     * LeadResource) і відкривай дію EditLead::createReminderAction() (наявна дія «Додати нагадування для ліда»).
     * Спосіб автоматично відкрити дію з адреси перевірити під час переходу. $legacyId тоді замінити на id заявки.
     */
    public static function leadAddReminder(int $legacyId): string
    {
        return self::lead($legacyId).'?add_reminder=1';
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
