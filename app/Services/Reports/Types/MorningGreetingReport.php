<?php

namespace App\Services\Reports\Types;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\MorningGreeting\MorningGreetingService;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;

/**
 * «Ранкове привітання» (АІ-помічник): ОДНЕ спільне привітання на день, однаковий текст для всіх одержувачів
 * (рішення власника 18.12.2026). Текст пише AI один раз за день (MorningGreetingService), звіт лише читає його.
 * Лише пн–пт: у вихідні (і суботу) привітання немає. Час задається на сторінці «Звіти в Telegram» (за замовчуванням 10:00).
 * docs/modules/morning-greeting.md
 */
class MorningGreetingReport implements ReportType
{
    public function __construct(private MorningGreetingService $greetings) {}

    public function label(): string
    {
        return 'Ранкове привітання для всіх (АІ-помічник)';
    }

    public function optionFields(): array
    {
        return [
            Toggle::make('options.test_header')
                ->label('ТИМЧАСОВО: рядок «Тест» зверху (лише для перевірки)')
                ->default(false),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $kyiv = $now->setTimezone('Europe/Kyiv');
        if ($kyiv->dayOfWeekIso > 5) {
            return null;
        }

        // Захист від повторної відправки за київською датою: цьому користувачеві за розкладом сьогодні вже йшло.
        if ($user && $this->alreadySentToday($report, $user, $kyiv)) {
            return null;
        }

        $greeting = $this->greetings->forDay($kyiv);
        $text = $this->greetings->safeText($greeting);

        $lines = [];
        if ($report->option('test_header', false)) {
            $lines[] = '🧪 <i>Тест · ранкове привітання</i>';
            $lines[] = '';
        }
        $lines[] = e($text);

        // Погодну фразу склав PHP з перевірених даних MET Norway (не AI), вона йде як є. Підпис джерела в повідомленні не потрібен (рішення власника 18.12.2026).
        $phrase = $greeting->facts['weather_phrase'] ?? null;
        if (is_string($phrase) && $phrase !== '' && ($greeting->facts['attribution'] ?? false) === true) {
            $lines[] = '';
            $lines[] = e($phrase);
        }

        return ['text' => implode("\n", $lines), 'keyboard' => [], 'no_tracking' => true];
    }

    /** Чи йшло цьому користувачеві привітання за розкладом у ту саму київську дату (журнал telegram_report_sends). */
    protected function alreadySentToday(TelegramReport $report, User $user, CarbonImmutable $kyiv): bool
    {
        return $report->sends()
            ->where('user_id', $user->id)->where('status', 'sent')->whereNotNull('slot_at')
            ->whereBetween('created_at', [$kyiv->startOfDay()->utc(), $kyiv->endOfDay()->utc()])
            ->exists();
    }
}
