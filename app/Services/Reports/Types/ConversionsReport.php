<?php

namespace App\Services\Reports\Types;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Conversions\ConversionReport;
use App\Services\Conversions\ConversionSettings;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Select;

/**
 * Звіт про конверсії Google Ads: «1. Техніка» і «2. Менеджери» (заявки в «Новий», кнопки на заявки).
 * Текст будує App\Services\Conversions\ConversionReport (той самий, що й conversions:report).
 */
class ConversionsReport implements ReportType
{
    public function __construct(private ConversionReport $report) {}

    public function label(): string
    {
        return 'Конверсії Google Ads: техніка і менеджери';
    }

    public function optionFields(): array
    {
        return [
            Select::make('options.day')
                ->label('За який день')
                ->options(['previous' => 'За вчора (повний день)', 'today' => 'За сьогодні (проміжний)'])
                ->default('previous')
                ->required(),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $tz = (string) config('conversions.timezone', 'Europe/Kyiv');
        $kyivNow = $now->setTimezone($tz);
        $day = $report->option('day', 'previous') === 'today' ? $kyivNow : $kyivNow->subDay();

        $data = $this->report->forDay($day, ConversionSettings::mode());
        $data['partial'] = $day->isSameDay($kyivNow);

        // Ранковий звіт за вчора для керівників: жирний заголовок зверху (рішення власника 06.12.2026). Бот Claude (conversions:report) без нього.
        $header = $data['partial'] ? '' : "<b>Щоденний ранковий звіт</b>\n\n";

        return ['text' => $header.$this->report->message($data), 'keyboard' => $this->report->keyboard($data)];
    }
}
