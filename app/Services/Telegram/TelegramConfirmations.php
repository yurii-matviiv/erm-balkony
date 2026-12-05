<?php

namespace App\Services\Telegram;

use App\Models\TelegramConfirmation;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Прив'язка користувача до бота менеджерів і повідомлення з кнопкою підтвердження (docs/modules/telegram.md).
 *
 * Відповіді (Start, натискання кнопки) тут зчитуються через getUpdates: це працює локально й без webhook.
 * Коли з'явиться webhook на сервері, getUpdates вимикається (вони взаємовиключні), а processUpdate() лишається.
 */
class TelegramConfirmations
{
    /** Ролі, чиїм користувачам потрібен Telegram (рішення 05.12.2026). Вхід в ERM від is_active не залежить, тому дивимось на роль. */
    public const ROLES = ['super_admin', 'Керівник компанії', 'Керівник відділу продажу', 'Менеджер'];

    private const OFFSET_KEY = 'telegram.tasks.updates_offset';

    private const BOT_KEY = 'telegram.tasks.bot_username';

    public function __construct(private TelegramSender $telegram) {}

    /** Токен бота «Помічник БТВ» (окремий від бота заявок). */
    private function token(): ?string
    {
        return config('telegram.tasks_token') ?: null;
    }

    public function enabled(): bool
    {
        return $this->telegram->enabled($this->token()) && filled($this->token());
    }

    public function botUsername(): ?string
    {
        return Cache::remember(self::BOT_KEY, now()->addDay(), function () {
            $me = $this->telegram->call('getMe', [], $this->token());

            return is_array($me) ? ($me['username'] ?? null) : null;
        }) ?: null;
    }

    private function linkCode(User $user): string
    {
        return 'link_'.$user->id.'_'.substr(hash_hmac('sha256', 'tg-link-'.$user->id, (string) config('app.key')), 0, 12);
    }

    public function linkUrl(User $user): ?string
    {
        $bot = $this->botUsername();

        return $bot ? 'https://t.me/'.$bot.'?start='.$this->linkCode($user) : null;
    }

    /** Надіслати користувачу повідомлення з кнопкою «підтвердити» і записати його в журнал. */
    public function sendConfirmation(User $user, string $text, string $buttonText = 'Передзвонив', string $kind = 'test'): ?TelegramConfirmation
    {
        if (blank($user->telegram_chat_id)) {
            return null;
        }

        $row = TelegramConfirmation::create([
            'user_id' => $user->id,
            'kind' => $kind,
            'text' => $text,
        ]);

        $messageId = $this->telegram->sendWithButton($text, $user->telegram_chat_id, $buttonText, 'confirm:'.$row->id, $this->token());
        if ($messageId === null) {
            $row->delete();

            return null;
        }

        $row->update(['telegram_message_id' => $messageId, 'sent_at' => now()]);

        return $row;
    }

    /**
     * Зчитати нові події бота й обробити їх. Повертає лічильники для показу на сторінці.
     *
     * @return array{updates: int, linked: int, confirmed: int}
     */
    public function pollUpdates(): array
    {
        $stats = ['updates' => 0, 'linked' => 0, 'confirmed' => 0];

        // Увімкнений вебхук: Telegram сам надсилає події, getUpdates тоді не працює (конфлікт), тож не опитуємо.
        if (filled(config('telegram.tasks_webhook_secret'))) {
            return $stats;
        }

        $offset = (int) Cache::get(self::OFFSET_KEY, 0);
        $updates = $this->telegram->call('getUpdates', [
            'offset' => $offset,
            'timeout' => 0,
            'allowed_updates' => json_encode(['message', 'callback_query']),
        ], $this->token());

        if (! is_array($updates)) {
            return $stats;
        }

        foreach ($updates as $update) {
            $stats['updates']++;
            $result = $this->processUpdate($update);
            $stats['linked'] += $result === 'linked' ? 1 : 0;
            $stats['confirmed'] += $result === 'confirmed' ? 1 : 0;
            Cache::forever(self::OFFSET_KEY, ((int) ($update['update_id'] ?? 0)) + 1);
        }

        return $stats;
    }

    /** @return 'linked'|'confirmed'|null */
    public function processUpdate(array $update): ?string
    {
        if (isset($update['callback_query'])) {
            return $this->handleCallback($update['callback_query']);
        }

        $message = $update['message'] ?? null;
        if (! $message || ($message['chat']['type'] ?? '') !== 'private') {
            return null;
        }

        $text = trim((string) ($message['text'] ?? ''));
        $chatId = (string) $message['chat']['id'];

        // Будь-який /start без правильного посилання: підказуємо, що робити (щоб менеджер бачив відповідь, а не тишу).
        if (! preg_match('/^\/start link_(\d+)_([a-f0-9]{12})$/', $text, $m)) {
            if (str_starts_with($text, '/start')) {
                $this->telegram->send('Привіт! Щоб підключити мене, відкрийте CRM і натисніть кнопку «Підключитись».', $chatId, $this->token());
            }

            return null;
        }

        $user = User::find((int) $m[1]);
        if (! $user || ! hash_equals($this->linkCode($user), 'link_'.$m[1].'_'.$m[2])) {
            $this->telegram->send('Це посилання застаріло. Відкрийте CRM і натисніть «Підключитись» ще раз.', $chatId, $this->token());

            return null;
        }

        $user->forceFill(['telegram_chat_id' => $chatId, 'telegram_linked_at' => now()])->save();
        $this->telegram->send(
            "✅ <b>Дякую, підключено!</b>\nВи в ERM як <b>".e($user->name)."</b>.\n\n".
            "Тепер я допомагатиму вам: стежитиму за заявками та дзвінками й нагадуватиму, коли треба зайнятися клієнтом.\n".
            'Коли потрібне ваше підтвердження, просто натисніть кнопку під моїм повідомленням.',
            $chatId,
            $this->token()
        );

        return 'linked';
    }

    private function handleCallback(array $callback): ?string
    {
        $data = (string) ($callback['data'] ?? '');
        if (! preg_match('/^confirm:(\d+)$/', $data, $m)) {
            return null;
        }

        $row = TelegramConfirmation::with('user')->find((int) $m[1]);
        $fromId = (string) ($callback['from']['id'] ?? '');

        // Підтверджувати може лише той, кому надіслано.
        if (! $row || (string) $row->user?->telegram_chat_id !== $fromId) {
            $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'Це повідомлення не для вас'], $this->token());

            return null;
        }

        if (! $row->confirmed_at) {
            $row->update(['confirmed_at' => now()]);
        }

        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'Прийнято ✅'], $this->token());
        $this->telegram->call('editMessageText', [
            'chat_id' => $fromId,
            'message_id' => $row->telegram_message_id,
            'parse_mode' => 'HTML',
            'text' => $this->telegram->sanitize($row->text)."\n\n✅ <b>Підтверджено</b> ".now('Europe/Kyiv')->format('H:i'),
        ], $this->token());

        return 'confirmed';
    }
}
