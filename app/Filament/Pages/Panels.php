<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

/**
 * Окрема сторінка «Панелі» з тим самим компонентом `panel-switcher`. Рішення користувача:
 * фактично на неї не потрапляємо — блоки показує Дашборд, а вхід «Панелі» з меню біля аватара
 * веде на Дашборд. Сторінка лишається, щоб за потреби підключити компонент окремо.
 * Див. docs/arch/positions.md.
 */
class Panels extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'panels';

    protected static ?string $title = 'Панелі';

    protected string $view = 'filament.pages.panels';

    public function mount(): void
    {
        $this->redirect(Dashboard::getUrl());
    }
}
