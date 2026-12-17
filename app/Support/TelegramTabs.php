<?php

namespace App\Support;

use App\Filament\Pages\ManagerConfirmations;
use App\Filament\Pages\TelegramAssistant;
use App\Filament\Pages\TelegramHub;
use App\Filament\Pages\TelegramUserActivity;
use App\Filament\Resources\TelegramReportResource;
use App\Filament\Resources\TelegramReportResource\Pages\ListTelegramReports;

/**
 * Рядок «вкладок» зверху сторінок Telegram. Вигляд як у вкладок, але це посилання на окремі сторінки; поточна підсвічена.
 * Нова сторінка Telegram: додати її в pages() і в TelegramHub::sections(). Рядок підключається до сторінок
 * у AppServiceProvider (render hook), у самих сторінках нічого додавати не треба.
 */
class TelegramTabs
{
    /**
     * Ключ = клас сторінки. also = інші сторінки, на яких ця вкладка теж підсвічена й показується рядок вкладок
     * (активність у боті відкривається з «Підтвердження менеджерів»).
     *
     * @return array<string, array{label: string, url: callable, also?: list<string>}>
     */
    public static function pages(): array
    {
        return [
            TelegramHub::class => ['label' => 'Огляд', 'url' => fn () => TelegramHub::getUrl()],
            ListTelegramReports::class => ['label' => 'Звіти в Telegram', 'url' => fn () => TelegramReportResource::getUrl('index')],
            TelegramAssistant::class => ['label' => 'Помічник по заявках', 'url' => fn () => TelegramAssistant::getUrl()],
            ManagerConfirmations::class => [
                'label' => 'Підтвердження менеджерів',
                'url' => fn () => ManagerConfirmations::getUrl(),
                'also' => [TelegramUserActivity::class],
            ],
        ];
    }

    /** @return list<array{label: string, url: string, active: bool}> */
    public static function items(string $currentPageClass): array
    {
        $items = [];

        foreach (self::pages() as $class => $tab) {
            $items[] = [
                'label' => $tab['label'],
                'url' => ($tab['url'])(),
                'active' => $class === $currentPageClass || in_array($currentPageClass, $tab['also'] ?? [], true),
            ];
        }

        return $items;
    }
}
