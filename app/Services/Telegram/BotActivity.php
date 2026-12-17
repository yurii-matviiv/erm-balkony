<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotEvent;
use App\Models\User;

/**
 * Облік активності з ботом «АІ-помічник БТВ». Кнопки-посилання Telegram боту не повідомляє, тому кожне посилання
 * в повідомленні веде спершу на підписану адресу ERM /tg/go на хостингу (запис «click»), а звідти — куди треба.
 */
class BotActivity
{
    public function message(User $user, ?string $source = null): void
    {
        TelegramBotEvent::create(['user_id' => $user->id, 'kind' => 'message', 'source' => $source]);
    }

    public function click(User $user, ?string $source = null, ?string $subject = null): void
    {
        TelegramBotEvent::create(['user_id' => $user->id, 'kind' => 'click', 'source' => $source, 'subject' => $subject ? mb_substr($subject, 0, 250) : null]);
    }

    /**
     * Посилання, що рахує натискання цього працівника і веде на $target. Завжди на хостингу (telegram.tracking_url).
     * Підпис — HMAC токеном бота (однаковий локально й на хостингу, на відміну від APP_KEY), тож і тест з локальної копії
     * рахується на хостингу. Працівник — за legacy_id (однаковий в обох базах), інакше за id.
     */
    public function trackedUrl(User $user, string $target, ?string $source = null): string
    {
        $params = array_filter([
            'l' => $user->legacy_id ? (string) $user->legacy_id : null,
            'u' => $user->legacy_id ? null : (string) $user->id,
            's' => $source,
            'to' => $target,
        ], fn ($v) => $v !== null && $v !== '');
        $params['sig'] = $this->signature($params);

        return rtrim((string) config('telegram.tracking_url'), '/').'/tg/go?'.http_build_query($params);
    }

    /** @param  array<string, string>  $params  параметри без sig */
    public function signature(array $params): string
    {
        unset($params['sig']);
        ksort($params);

        return substr(hash_hmac('sha256', http_build_query($params), (string) config('telegram.tasks_token')), 0, 20);
    }

    public function resolveUser(array $params): ?User
    {
        if (! empty($params['l'])) {
            return User::where('legacy_id', (int) $params['l'])->first();
        }

        return ! empty($params['u']) ? User::find((int) $params['u']) : null;
    }

    /**
     * Повідомлення з усіма посиланнями (кнопки і <a href> у тексті), загорнутими в облік натискань.
     *
     * @param  array{text: string, keyboard?: array, no_tracking?: bool}  $message
     * @return array{text: string, keyboard: array}
     */
    public function track(array $message, User $user, ?string $source = null): array
    {
        // Повідомлення без обліку натискань (ключ no_tracking, напр. підказки АІ-помічника): посилання лишаються прямими.
        if ($message['no_tracking'] ?? false) {
            return ['text' => $message['text'], 'keyboard' => $message['keyboard'] ?? []];
        }

        $keyboard = array_map(fn (array $row) => array_map(
            fn (array $b) => isset($b['url']) ? ['url' => $this->trackedUrl($user, $b['url'], $source)] + $b : $b,
            $row,
        ), $message['keyboard'] ?? []);

        $text = preg_replace_callback('/href="([^"]+)"/', function (array $m) use ($user, $source) {
            $url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);

            return 'href="'.htmlspecialchars($this->trackedUrl($user, $url, $source), ENT_QUOTES).'"';
        }, $message['text']);

        return ['text' => $text, 'keyboard' => $keyboard];
    }
}
