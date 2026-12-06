<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotEvent;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Облік активності з ботом «АІ-помічник БТВ». Кнопки-посилання Telegram боту не повідомляє, тому кожне посилання
 * в повідомленні веде спершу на підписану адресу ERM /tg/go (запис «click»), а звідти — куди треба.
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

    /** Посилання, що рахує натискання цього працівника і веде на $target. */
    public function trackedUrl(User $user, string $target, ?string $source = null): string
    {
        return URL::signedRoute('tg.go', ['u' => $user->id, 's' => $source, 'to' => $target]);
    }

    /**
     * Повідомлення з усіма посиланнями (кнопки і <a href> у тексті), загорнутими в облік натискань.
     *
     * @param  array{text: string, keyboard?: array}  $message
     * @return array{text: string, keyboard: array}
     */
    public function track(array $message, User $user, ?string $source = null): array
    {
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
