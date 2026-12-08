<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramConfirmations;
use App\Services\Telegram\TelegramSender;
use Illuminate\Console\Command;

/**
 * Керування вебхуком бота «Помічник БТВ» (docs/modules/telegram.md).
 *   php artisan telegram:webhook set      підключити вебхук (потрібні TELEGRAM_TASKS_WEBHOOK_SECRET і APP_URL з https)
 *   php artisan telegram:webhook info     показати стан (адреса, помилки, скільки подій чекає)
 *   php artisan telegram:webhook delete   вимкнути вебхук і повернутись до опитування
 *   php artisan telegram:webhook commands записати меню команд бота (/menu)
 *   php artisan telegram:webhook clear    одноразово прибрати постійні кнопки під полем вводу (були надіслані 08.12.2026)
 */
class TelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {action=info : set | info | delete} {--url= : повна адреса замість APP_URL}';

    protected $description = 'Підключити, показати або вимкнути вебхук бота «Помічник БТВ»';

    public function handle(TelegramSender $telegram, TelegramConfirmations $confirmations): int
    {
        $token = config('telegram.tasks_token');
        if (blank($token)) {
            $this->error('TELEGRAM_TASKS_BOT_TOKEN не заданий у .env');

            return self::FAILURE;
        }

        switch ($this->argument('action')) {
            case 'set':
                $secret = (string) config('telegram.tasks_webhook_secret');
                if ($secret === '') {
                    $this->error('TELEGRAM_TASKS_WEBHOOK_SECRET порожній. Додай його в .env і виконай php artisan config:clear.');

                    return self::FAILURE;
                }
                $url = $this->option('url') ?: url('/api/telegram/tasks-webhook');
                if (! str_starts_with($url, 'https://')) {
                    $this->error("Telegram приймає лише https-адреси. Зараз: {$url}. Перевір APP_URL або передай --url=");

                    return self::FAILURE;
                }
                $ok = $telegram->call('setWebhook', [
                    'url' => $url,
                    'secret_token' => $secret,
                    'allowed_updates' => json_encode(['message', 'callback_query']),
                    'drop_pending_updates' => 'false',
                ], $token);
                $this->line($ok ? "Вебхук підключено: {$url}" : 'Не вдалося підключити (дивись storage/logs/laravel.log)');

                return $ok ? self::SUCCESS : self::FAILURE;

            case 'commands':
                $ok = $telegram->call('setMyCommands', ['commands' => json_encode([
                    ['command' => 'menu', 'description' => 'Звіти за запитом (кнопки)'],
                ], JSON_UNESCAPED_UNICODE)], $token);
                $this->line($ok ? 'Меню команд записано.' : 'Не вдалося записати меню (дивись storage/logs/laravel.log)');

                return $ok ? self::SUCCESS : self::FAILURE;

            case 'clear':
                $n = 0;
                foreach (\App\Models\User::whereNotNull('telegram_chat_id')->get() as $u) {
                    if (app(\App\Services\Reports\OnDemandReports::class)->availableTypes($u) !== []) {
                        app(\App\Services\Reports\OnDemandReports::class)->clearOldKeyboard($u, (string) $u->telegram_chat_id, 'Звіти за запитом тепер у меню: натисніть «Menu» → «Звіти за запитом».');
                        $n++;
                    }
                }
                $this->line("Кнопки прибрано в чатах: {$n}");

                return self::SUCCESS;

            case 'delete':
                $ok = $telegram->call('deleteWebhook', ['drop_pending_updates' => 'false'], $token);
                $this->line($ok ? 'Вебхук вимкнено. Прибери TELEGRAM_TASKS_WEBHOOK_SECRET з .env, щоб повернути опитування.' : 'Не вдалося вимкнути');

                return $ok ? self::SUCCESS : self::FAILURE;

            default:
                $info = $telegram->call('getWebhookInfo', [], $token);
                if (! is_array($info)) {
                    $this->error('Не вдалося отримати стан');

                    return self::FAILURE;
                }
                $this->line('Адреса: '.($info['url'] ?: '(вебхук не підключено)'));
                $this->line('Подій у черзі: '.($info['pending_update_count'] ?? 0));
                if (! empty($info['last_error_message'])) {
                    $this->warn('Остання помилка: '.$info['last_error_message']);
                }

                return self::SUCCESS;
        }
    }
}
