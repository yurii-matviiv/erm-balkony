<?php

namespace App\Services\Reports;

use App\Models\TelegramReport;
use App\Models\User;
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
     * Текст (HTML Telegram) і кнопки-посилання для одного одержувача; null = цьому одержувачу слати нічого.
     * Звіт, однаковий для всіх, ігнорує $user; персональний (менеджеру — його заявки) будується по ньому.
     *
     * @return array{text: string, keyboard: array<int, array<int, array{text: string, url: string}>>}|null
     */
    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array;
}
