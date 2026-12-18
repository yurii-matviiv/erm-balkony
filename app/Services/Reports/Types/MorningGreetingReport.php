<?php

namespace App\Services\Reports\Types;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;

/**
 * «Ранкове привітання»: ОДИН фіксований текст для всіх одержувачів, пн–пт (рішення власника 18.12.2026).
 * Без AI, без погоди, без бази: просто привітання. Час задається на сторінці «Звіти в Telegram» (за замовчуванням 10:00).
 * docs/modules/morning-greeting.md
 */
class MorningGreetingReport implements ReportType
{
    public const TEXT = 'Доброго ранку! ☀️ Сьогодні я буду вам допомагати. Давайте спробуємо разом покращити наші результати! 🚀';

    public function label(): string
    {
        return 'Ранкове привітання для всіх';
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
        // Субота й неділя: привітання немає.
        if ($now->setTimezone('Europe/Kyiv')->dayOfWeekIso > 5) {
            return null;
        }

        // Захист від повторної відправки за київською датою: цьому користувачеві за розкладом сьогодні вже йшло.
        if ($user && $this->alreadySentToday($report, $user, $now->setTimezone('Europe/Kyiv'))) {
            return null;
        }

        return $this->payload($report);
    }

    /** Тест («Тест мені»): той самий текст, без перевірки вихідних і повтору. */
    public function buildPreview(TelegramReport $report, CarbonImmutable $now): array
    {
        return $this->payload($report);
    }

    private function payload(TelegramReport $report): array
    {
        $lines = [];
        if ($report->option('test_header', false)) {
            $lines[] = '🧪 <i>Тест · ранкове привітання</i>';
            $lines[] = '';
        }
        $lines[] = e(self::TEXT);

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
