<?php

namespace App\Services\Reports;

use App\Models\TelegramReport;
use App\Models\TelegramReportSend;
use App\Models\User;
use App\Services\Reports\Types\MorningGreetingReport;
use App\Services\Telegram\BotActivity;
use App\Services\Telegram\TelegramSender;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Розсилка звітів у Telegram ботом ERM «Помічник БТВ» (telegram.tasks_token) в особисті чати (users.telegram_chat_id).
 * Запланований час, що настав за останні CATCH_UP_MINUTES і ще не відправлявся (журнал telegram_report_sends), шлеться:
 * пропущена хвилина планувальника не губить звіт, а повторно той самий час не шлеться.
 */
class ReportDispatcher
{
    public const CATCH_UP_MINUTES = 30;

    public function __construct(private TelegramSender $telegram, private BotActivity $activity) {}

    /** Запуск із планувальника: усі увімкнені звіти, чий час настав. Повертає кількість відправлених повідомлень. */
    public function runDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        foreach (TelegramReport::query()->where('enabled', true)->get() as $report) {
            foreach ($this->dueSlots($report, $now) as $slot) {
                $sent += $this->send($report, $now, 'schedule', $slot);
            }
        }

        return $sent;
    }

    /** @return array<int, CarbonImmutable> заплановані моменти (UTC), що настали й ще не відправлені */
    public function dueSlots(TelegramReport $report, CarbonImmutable $now): array
    {
        $local = $now->setTimezone($report->timezone ?: 'Europe/Kyiv');
        $slots = [];

        foreach ((array) $report->times as $time) {
            if (! preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim((string) $time), $m)) {
                continue;
            }

            // Сьогодні й учора за місцевим часом звіту (щоб 23:50 не загубилось після півночі).
            foreach ([$local, $local->subDay()] as $day) {
                $slot = $day->setTime((int) $m[1], (int) $m[2])->utc();

                if ($slot->lte($now) && $slot->gt($now->subMinutes(self::CATCH_UP_MINUTES))
                    && ! $report->sends()->where('slot_at', $slot)->exists()) {
                    $slots[] = $slot;
                }
            }
        }

        return $slots;
    }

    /**
     * Будує звіт і шле кожному одержувачу (або лише $only). Кожна спроба йде в журнал. Повертає кількість доставлених.
     *
     * @param  Collection<int, User>|null  $only
     */
    public function send(TelegramReport $report, CarbonImmutable $now, string $kind, ?CarbonImmutable $slot = null, ?Collection $only = null, ?User $deliverTo = null): int
    {
        $log = fn (?User $user, string $status, ?string $error = null) => TelegramReportSend::create([
            'telegram_report_id' => $report->id, 'user_id' => $user?->id, 'slot_at' => $slot,
            'kind' => $kind, 'status' => $status, 'error' => $error ? mb_substr($error, 0, 250) : null,
        ]);

        $type = ReportRegistry::make($report->type);
        $token = config('telegram.tasks_token');

        if (! $type || blank($token)) {
            $log(null, 'failed', ! $type ? "Невідомий тип звіту {$report->type}" : 'Не задано TELEGRAM_TASKS_BOT_TOKEN');

            return 0;
        }

        $recipients = $only ?? $report->recipients();
        if ($recipients->isEmpty()) {
            $log(null, 'skipped', 'Немає одержувачів');

            return 0;
        }

        $delivered = 0;
        foreach ($recipients as $user) {
            // $deliverTo: звіт будується для $user, а надсилається іншому (перевірка «очима» працівника).
            $target = $deliverTo ?? $user;
            if (blank($target->telegram_chat_id)) {
                $log($user, 'skipped', 'Не підключив бот «АІ-помічник БТВ»');

                continue;
            }

            $payload = $kind === 'test' && $type instanceof MorningGreetingReport
                ? $type->buildPreview($report, $now)
                : $type->build($report, $now, $user);
            if ($payload === null) {
                $log($user, 'skipped', 'Немає що надсилати');

                continue;
            }

            // Тип може повернути одне повідомлення або кілька (messages), наприклад «твої» і «спільні» дзвінки.
            $ok = true;
            foreach ($payload['messages'] ?? [$payload] as $message) {
                $message = $this->activity->track($message, $target, $report->type);
                $sent = $this->telegram->sendWithKeyboard($message['text'], $target->telegram_chat_id, $message['keyboard'], (string) $token);
                if ($sent) {
                    $this->activity->message($target, $report->type);
                }
                $ok = $sent && $ok;
            }

            if ($ok) {
                $log($user, 'sent');
                $delivered++;
            } else {
                $log($user, 'failed', 'Telegram не прийняв (див. storage/logs)');
            }
        }

        return $delivered;
    }
}
