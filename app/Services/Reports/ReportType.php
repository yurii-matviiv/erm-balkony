<?php

namespace App\Services\Reports;

use App\Models\TelegramReport;
use Carbon\CarbonImmutable;

/**
 * Тип звіту в Telegram. Новий звіт = новий клас + рядок у ReportRegistry::TYPES; кому й коли слати задається на сторінці
 * «Звіти в Telegram», а не в коді.
 */
interface ReportType
{
    /** Назва типу для вибору на сторінці. */
    public function label(): string;

    /**
     * Поля параметрів типу у формі звіту (компоненти Filament з назвами options.*).
     *
     * @return array<int, mixed>
     */
    public function optionFields(): array;

    /**
     * Текст (HTML Telegram) і кнопки-посилання; null = сьогодні слати нічого.
     *
     * @return array{text: string, keyboard: array<int, array<int, array{text: string, url: string}>>}|null
     */
    public function build(TelegramReport $report, CarbonImmutable $now): ?array;
}
