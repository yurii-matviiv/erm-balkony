<?php

namespace App\Services\Reports;

use App\Services\Reports\Types\ConversionsReport;

/** Довідник типів звітів у Telegram (ключ => клас). Ключ зберігається в telegram_reports.type. */
class ReportRegistry
{
    public const TYPES = [
        'conversions' => ConversionsReport::class,
    ];

    public static function make(string $type): ?ReportType
    {
        $class = self::TYPES[$type] ?? null;

        return $class ? app($class) : null;
    }

    /** @return array<string, string> ключ => назва */
    public static function options(): array
    {
        return collect(self::TYPES)->map(fn (string $class) => app($class)->label())->all();
    }
}
