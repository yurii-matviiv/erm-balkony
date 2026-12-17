<?php

namespace App\Filament\Pages;

use App\Filament\Resources\TelegramReportResource;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;

/**
 * «Telegram»: єдиний пункт меню для всього, що стосується бота. Сторінка лише веде до розділів:
 * розклад розсилок, помічник по заявках, активність у боті. Нова сторінка Telegram = новий рядок у sections().
 * Окремих пунктів меню для цих сторінок немає (shouldRegisterNavigation = false), щоб меню не розросталось.
 */
class TelegramHub extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Telegram';

    protected static ?string $title = 'Telegram';

    protected static ?string $slug = 'telegram';

    protected static string|\UnitEnum|null $navigationGroup = 'Налаштування';

    protected static ?int $navigationSort = 12;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected string $view = 'filament.pages.telegram-hub';

    public static function canAccess(): bool
    {
        return TelegramReportResource::canViewAny();
    }

    /**
     * Розділи, які користувач може відкрити.
     *
     * @return list<array{title: string, text: string, url: string, button: string}>
     */
    public function sections(): array
    {
        $sections = [];

        if (TelegramReportResource::canViewAny()) {
            $sections[] = [
                'title' => 'Звіти в Telegram',
                'text' => 'Розклад розсилок: які звіти бот надсилає, кому, о котрій годині, увімкнено чи ні. Тут же кнопки «Тест мені» і «Надіслати зараз усім».',
                'url' => TelegramReportResource::getUrl('index'),
                'button' => 'Відкрити звіти',
            ];

            $sections[] = [
                'title' => 'Помічник по заявках',
                'text' => 'Підказки менеджерам по їхніх заявках: за якими правилами бот перевіряє заявки, що пише менеджеру, і тест «як це бачить менеджер».',
                'url' => TelegramAssistant::getUrl(),
                'button' => 'Відкрити помічника',
            ];
        }

        if (TelegramUserActivity::canAccess()) {
            $sections[] = [
                'title' => 'Активність у боті',
                'text' => 'Хто з менеджерів підключив бота і як ним користується. Відкривається по менеджеру зі сторінки «Підтвердження менеджерів».',
                'url' => ManagerConfirmations::getUrl(),
                'button' => 'Відкрити підтвердження менеджерів',
            ];
        }

        return $sections;
    }
}
