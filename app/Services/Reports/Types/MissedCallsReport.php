<?php

namespace App\Services\Reports\Types;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Binotel\MissedCallsService;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Facades\Log;

/**
 * Незакриті пропущені дзвінки Binotel через АІ-помічника (логіка пошуку — MissedCallsService, як calls:missed-notify).
 * Кожен одержувач: окремо «твої» (менеджер заявки/замовлення клієнта = він) і окремо «спільні» (менеджера немає).
 * Немає ні своїх, ні спільних — нічого не надсилається. Binotel опитується один раз на розсилку, не на кожного.
 */
class MissedCallsReport implements ReportType
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $items = null;

    public function __construct(private MissedCallsService $service) {}

    public function label(): string
    {
        return 'Незакриті пропущені дзвінки (свої і спільні)';
    }

    public function optionFields(): array
    {
        return [
            Toggle::make('options.workdays_only')->label('Лише в робочі дні (пн–пт)')->default(true),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $kyiv = $now->setTimezone((string) config('missed_calls.timezone', 'Europe/Kyiv'));
        if (! $user || ($report->option('workdays_only', true) && $kyiv->isWeekend())) {
            return null;
        }

        if ($this->items === null) {
            try {
                $this->items = $this->service->unresolved($kyiv);
            } catch (\Throwable $e) {
                Log::warning('MissedCallsReport: перевірка Binotel не вдалася', ['error' => $e->getMessage()]);
                $this->items = [];
            }
        }

        $mine = array_values(array_filter($this->items, fn ($i) => $this->service->managerOf($i)?->id === $user->id));
        $shared = array_values(array_filter($this->items, fn ($i) => $this->service->managerOf($i) === null));

        // Telegram приймає до 4096 символів: великі списки ділимо по 8 дзвінків на повідомлення.
        $messages = [];
        foreach ([
            [$mine, 'Твої незакриті пропущені', 'Це клієнти, за якими відповідальний ти. Передзвони їм, будь ласка 🙏'],
            [$shared, 'Спільні пропущені (без менеджера)', '📢 Менеджера в цих клієнтів немає, це повідомлення отримали всі. Хто вільний, передзвоніть і візьміть клієнта на себе.'],
        ] as [$items, $title, $intro]) {
            foreach (array_chunk($items, 8) as $n => $chunk) {
                $messages[] = ['text' => $this->service->message($chunk, $kyiv, $title.($n > 0 ? ' (продовження)' : ''), $n === 0 ? $intro : null, 'manager'), 'keyboard' => []];
            }
        }

        return $messages ? ['messages' => $messages] : null;
    }
}
