<?php

namespace App\Services\Reports;

use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Після підключення до АІ-помічника: повідомлення «що ви отримуватимете» (увімкнені звіти, де працівник серед одержувачів,
 * з часом) і одразу перші звіти — його заявки в «Новий», пропущені дзвінки тощо (рішення власника 06.12.2026).
 * Нічого надсилати — лише вітання з підключенням (його шле TelegramConfirmations).
 */
class WelcomeMessage
{
    public function __construct(private TelegramSender $telegram, private ReportDispatcher $dispatcher) {}

    /** Звіти, які отримуватиме працівник. $all = і вимкнені (для перевірки). */
    public function reportsFor(User $user, bool $all = false): Collection
    {
        return TelegramReport::query()
            ->when(! $all, fn ($q) => $q->where('enabled', true))
            ->get()
            ->filter(fn (TelegramReport $r) => $r->recipients()->contains('id', $user->id))
            ->values();
    }

    public function text(Collection $reports): ?string
    {
        if ($reports->isEmpty()) {
            return null;
        }

        $lines = ['📋 <b>Що я надсилатиму вам</b>', ''];
        foreach ($reports as $r) {
            $lines[] = '• <b>'.e($r->name).'</b>: '.$this->when($r);
        }
        $lines[] = '';
        $lines[] = 'Кнопки в повідомленнях відкривають заявку в CRM. Нижче — перше таке повідомлення вже зараз 👇';

        return implode("\n", $lines);
    }

    /** Надіслати опис і перші звіти. $to — куди слати (за замовчуванням сам працівник; для тесту — інший). */
    public function send(User $user, ?User $to = null, bool $all = false): void
    {
        $to ??= $user;
        $reports = $this->reportsFor($user, $all);
        $token = (string) config('telegram.tasks_token');

        if (blank($to->telegram_chat_id)) {
            return;
        }

        // Пропозиція функції «нагадування по заявках»: кнопка → TelegramConfirmations::handleCallback (want:reminders).
        $this->telegram->sendWithButton(
            'Також, якщо хочеш, я можу надсилати тобі нагадування по заявках, які ти створюєш у CRM. Якщо тобі це потрібно, натисни кнопку нижче 👇',
            $to->telegram_chat_id, 'Хочу отримати цю функцію', 'want:reminders', $token
        );

        if (! ($text = $this->text($reports))) {
            return;
        }

        $this->telegram->send($text, $to->telegram_chat_id, $token);

        foreach ($reports as $report) {
            $this->dispatcher->send($report, CarbonImmutable::now(), 'welcome', null, collect([$user]), $to);
        }
    }

    private function when(TelegramReport $r): string
    {
        $times = array_values((array) $r->times);
        $tz = $r->timezone === 'Europe/Oslo' ? 'за Осло' : 'за Києвом';
        $days = ($r->options['workdays_only'] ?? false) ? 'у робочі дні' : 'щодня';

        // Без «N разів на день»: якщо нема чого слати, повідомлення не приходить, не лякаємо кількістю (власник).
        if (count($times) > 3) {
            return "{$days} з {$times[0]} до ".end($times)." {$tz}";
        }

        return "{$days} о ".implode(' і ', $times)." {$tz}";
    }
}
