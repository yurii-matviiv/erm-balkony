<?php

namespace App\Services\Reports;

use App\Services\Reports\Types\CallGclidShareReport;
use App\Services\Reports\Types\ConversionsReport;
use App\Services\Reports\Types\ManagerConversionReport;
use App\Services\Reports\Types\ManagerHintsReport;
use App\Services\Reports\Types\ManagerNewLeadsReport;
use App\Services\Reports\Types\MissedCallsReport;
use App\Services\Reports\Types\MorningGreetingReport;
use App\Services\Reports\Types\RestorationStatusReport;

/** Довідник типів звітів у Telegram (ключ => клас). Ключ зберігається в telegram_reports.type. */
class ReportRegistry
{
    public const TYPES = [
        'conversions' => ConversionsReport::class,
        'manager_conversion' => ManagerConversionReport::class,
        'manager_new_leads' => ManagerNewLeadsReport::class,
        'manager_hints' => ManagerHintsReport::class,
        'restoration_status' => RestorationStatusReport::class,
        'morning_greeting' => MorningGreetingReport::class,
        'missed_calls' => MissedCallsReport::class,
        'call_gclid_share' => CallGclidShareReport::class,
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
