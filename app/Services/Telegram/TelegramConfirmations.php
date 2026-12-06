<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotMessage;
use App\Models\TelegramConfirmation;
use App\Models\User;
use App\Services\Reports\WelcomeMessage;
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
        app(BotActivity::class)->message($user, 'confirmation');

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

                return null;
            }

            return $this->forwardToOwner($message, $chatId);
        }

        $user = User::find((int) $m[1]);
        if (! $user || ! hash_equals($this->linkCode($user), 'link_'.$m[1].'_'.$m[2])) {
            $this->telegram->send('Це посилання застаріло. Відкрийте CRM і натисніть «Підключитись» ще раз.', $chatId, $this->token());

            return null;
        }

        $user->forceFill(['telegram_chat_id' => $chatId, 'telegram_linked_at' => now()])->save();
        $name = $this->greetingName($user);
        $this->telegram->send(
            ($name ? 'Вітаю, '.e($name).'! ✅' : 'Вітаю! ✅')."\n\n".
            "Підключення виконано. Тепер можете повернутися до роботи.\n\n".
            'Коли буде потрібно, я надішлю вам нагадування.',
            $chatId,
            $this->token()
        );

        // Одразу після вітання: що він отримуватиме і перші звіти. Після відповіді Telegram (Binotel може думати кілька секунд).
        dispatch(fn () => app(WelcomeMessage::class)->send($user->fresh()))->afterResponse();

        return 'linked';
    }

    /**
     * Ім'я для привітання в кличному відмінку («Анна» → «Анно»). Прізвище й по батькові не беремо.
     * Якщо правильно відмінити не вдається (напр. чоловіче ім'я на приголосну), повертає null, і привітання буде без імені.
     */
    private function greetingName(User $user): ?string
    {
        $tokens = preg_split('/\s+/u', trim((string) $user->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Якщо прізвище окремо — ім'я перше в «name»; якщо все в «name» — за порядком «Прізвище Ім'я По батькові» ім'я друге.
        $first = filled($user->last_name) ? ($tokens[0] ?? null) : ($tokens[1] ?? $tokens[0] ?? null);
        if (! $first) {
            return null;
        }

        $first = mb_convert_case($first, MB_CASE_TITLE, 'UTF-8');

        return match (true) {
            str_ends_with($first, 'ія') => mb_substr($first, 0, -2).'іє',
            str_ends_with($first, 'я') => mb_substr($first, 0, -1).'ю',
            str_ends_with($first, 'а') => mb_substr($first, 0, -1).'о',
            str_ends_with($first, 'ій') => mb_substr($first, 0, -2).'ію',
            default => null,
        };
    }

    /** Назви функцій, які працівник може попросити кнопкою (want:{ключ}). */
    public const FEATURES = ['reminders' => 'нагадування по заявках, які він створює в CRM'];

    /**
     * Працівник натиснув «Хочу отримати цю функцію»: дякуємо, рахуємо натискання і повідомляємо власника двома шляхами
     * (бот Claude і АІ-помічник у чат super_admin), щоб не пропустив (рішення власника 06.12.2026).
     */
    private function handleFeatureRequest(array $callback, string $feature): ?string
    {
        $fromId = (string) ($callback['from']['id'] ?? '');
        $user = User::with('roles')->where('telegram_chat_id', $fromId)->first();
        $label = self::FEATURES[$feature] ?? $feature;

        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'Дякую! Передав керівнику 👍'], $this->token());

        if ($msg = $callback['message'] ?? null) {
            $this->telegram->call('editMessageText', [
                'chat_id' => $fromId,
                'message_id' => $msg['message_id'],
                'parse_mode' => 'HTML',
                'text' => e((string) ($msg['text'] ?? ''))."\n\n✅ <b>Запит надіслано.</b> Керівник підключить функцію і повідомить.",
            ], $this->token());
        }

        if (! $user) {
            return null;
        }

        app(BotActivity::class)->click($user, 'feature', 'want:'.$feature);

        $text = "🙋 <b>Запит на функцію</b>\n\n"
            .'<b>'.e(trim($user->name.' '.$user->last_name)).'</b>'
            .(($role = $user->roles->pluck('name')->intersect(self::ROLES)->first() ?? $user->roles->first()?->name) ? ' ('.e($role).')' : '')
            ."\nхоче отримувати: <b>".e($label).'</b>'
            ."\n\n".now('Europe/Kyiv')->format('d.m.Y H:i').' (Київ). Натиснув кнопку в АІ-помічнику.';

        $this->notifyOwner($text);

        return 'feature_requested';
    }

    /**
     * Працівник написав боту сам (не /start): пересилаємо власнику мовчки, зберігаємо повністю в telegram_bot_messages
     * (для майбутнього ШІ) і раз на добу коротко відповідаємо, що бот поки не спілкується (рішення власника 06.12.2026). Рахується як активність. Невідомий чат (не підключений) — без відповіді, як раніше.
     */
    private function forwardToOwner(array $message, string $chatId): ?string
    {
        $user = User::with('roles')->where('telegram_chat_id', $chatId)->first();
        if (! $user) {
            return null;
        }

        $kinds = ['photo' => '📷 фото', 'voice' => '🎤 голосове', 'video' => '🎬 відео', 'video_note' => '🎬 відеоповідомлення',
            'document' => '📎 файл', 'sticker' => 'стікер', 'audio' => '🎵 аудіо', 'location' => '📍 геолокація', 'contact' => '👤 контакт'];
        $body = trim((string) ($message['text'] ?? $message['caption'] ?? ''));
        $kind = collect($kinds)->first(fn ($label, $key) => isset($message[$key]));

        app(BotActivity::class)->click($user, 'text', mb_substr($body !== '' ? $body : (string) $kind, 0, 250));

        $this->notifyOwner("💬 <b>Повідомлення в АІ-помічник</b>\n\n"
            .'<b>'.e(trim($user->name.' '.$user->last_name)).'</b>'
            .(($role = $user->roles->pluck('name')->intersect(self::ROLES)->first() ?? $user->roles->first()?->name) ? ' ('.e($role).')' : '')
            .' о '.now('Europe/Kyiv')->format('d.m H:i').":\n\n"
            .($kind ? '['.$kind.'] ' : '')
            .($body !== '' ? '«'.e(mb_substr($body, 0, 3000)).'»' : ''));

        TelegramBotMessage::create([
            'user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'in',
            'kind' => collect(array_keys($kinds))->first(fn ($k) => isset($message[$k])) ?? 'text',
            'text' => $body !== '' ? $body : null,
            'telegram_message_id' => $message['message_id'] ?? null,
            'payload' => $message,
        ]);

        // Людині не кажемо, що переслано (рішення власника 06.12.2026). Коротка відповідь, щоб не було тиші, не частіше разу на добу.
        $replied = TelegramBotMessage::where('chat_id', $chatId)->where('direction', 'out')
            ->where('created_at', '>=', now()->subDay())->exists();
        if (! $replied) {
            $reply = 'Я поки що не налаштований на спілкування. Якщо у тебе є питання, можеш писати сюди, але я не гарантую, що ти отримаєш відповідь 🙂';
            $this->telegram->send($reply, $chatId, $this->token());
            TelegramBotMessage::create(['user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'out', 'kind' => 'text', 'text' => $reply]);
        }

        return 'forwarded';
    }

    /** Повідомити власника двома шляхами, щоб не пропустив: бот Claude і АІ-помічник усім super_admin з підключеним ботом. */
    private function notifyOwner(string $text): void
    {
        if (filled($t = config('conversions.report.bot_token'))) {
            foreach (array_filter(array_map('trim', explode(',', (string) config('conversions.report.chat_id')))) as $chat) {
                $this->telegram->send($text, $chat, (string) $t);
            }
        }

        User::role('super_admin')->whereNotNull('telegram_chat_id')->get()
            ->each(fn (User $admin) => $this->telegram->send($text, $admin->telegram_chat_id, $this->token()));
    }

    private function handleCallback(array $callback): ?string
    {
        $data = (string) ($callback['data'] ?? '');
        if (preg_match('/^want:([a-z_]+)$/', $data, $w)) {
            return $this->handleFeatureRequest($callback, $w[1]);
        }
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
        app(BotActivity::class)->click($row->user, 'confirmation', 'confirm:'.$row->id);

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
