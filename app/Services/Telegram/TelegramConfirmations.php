<?php

namespace App\Services\Telegram;

use App\Models\TelegramBotMessage;
use App\Models\User;
use App\Services\Reports\OnDemandReports;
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

    /** Після кнопки «Надіслати питання»: наступне повідомлення з цього чату = питання власнику. */
    private const QUESTION_KEY = 'telegram.tasks.awaiting_question.';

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

    /**
     * Надіслати користувачу повідомлення з кнопкою «підтвердити». Окремої таблиці підтверджень нема (прибрано 07.12.2026):
     * натискання кнопки і саме повідомлення рахуються в активності (telegram_bot_events, source `confirmation`).
     */
    public function sendConfirmation(User $user, string $text, string $buttonText = 'Передзвонив', string $kind = 'test'): bool
    {
        if (blank($user->telegram_chat_id)) {
            return false;
        }

        $messageId = $this->telegram->sendWithButton($text, $user->telegram_chat_id, $buttonText, 'confirm:'.$user->id, $this->token());
        if ($messageId === null) {
            return false;
        }

        app(BotActivity::class)->message($user, 'confirmation');

        return true;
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

            // Звіти за запитом (/menu, /missed, /new): від підключеного працівника, раніше за «питання власнику».
            $reports = app(OnDemandReports::class);
            if (($command = $reports->parse($text)) && ($asker = User::where('telegram_chat_id', $chatId)->first())) {
                $reports->handleCommand($asker, $chatId, $command, ! str_starts_with($text, '/'));

                return 'report';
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
     * Працівник написав боту сам (не /start). Логіка власника (06.12.2026):
     * - звичайне повідомлення: стандартна відповідь «поки не налаштований…» з кнопкою «Надіслати питання» (щоразу), власнику НЕ пересилаємо;
     * - після кнопки бот просить написати питання, і НАСТУПНЕ повідомлення пересилається власнику (бот Claude + АІ-помічник), працівнику «передав».
     * Усі повідомлення зберігаються повністю в telegram_bot_messages (для майбутнього ШІ) і рахуються як активність. Непідключений чат — без відповіді.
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
        $kindKey = collect(array_keys($kinds))->first(fn ($k) => isset($message[$k]));
        $kind = $kindKey ? $kinds[$kindKey] : null;
        $isQuestion = Cache::pull(self::QUESTION_KEY.$chatId) !== null;

        app(BotActivity::class)->click($user, $isQuestion ? 'question' : 'text', mb_substr($body !== '' ? $body : (string) $kind, 0, 250));

        TelegramBotMessage::create([
            'user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'in',
            'kind' => $isQuestion ? 'question' : ($kindKey ?? 'text'),
            'text' => $body !== '' ? $body : null,
            'telegram_message_id' => $message['message_id'] ?? null,
            'payload' => $message,
        ]);

        if ($isQuestion) {
            $this->notifyOwner("❓ <b>Питання в АІ-помічник</b>\n\n"
                .'<b>'.e(trim($user->name.' '.$user->last_name)).'</b>'
                .(($role = $user->roles->pluck('name')->intersect(self::ROLES)->first() ?? $user->roles->first()?->name) ? ' ('.e($role).')' : '')
                .' о '.now('Europe/Kyiv')->format('d.m H:i').":\n\n"
                .($kind ? '['.$kind.'] ' : '')
                .($body !== '' ? '«'.e(mb_substr($body, 0, 3000)).'»' : ''));
            $this->reply($user, $chatId, 'Окей, я передав твоє питання 👍');

            return 'question';
        }

        $this->reply($user, $chatId, 'Я поки що не налаштований на спілкування. Якщо у тебе є питання, натисни кнопку нижче, і я його передам. Але я не гарантую, що ти отримаєш відповідь 🙂', [[['text' => '❓ Надіслати питання', 'callback_data' => 'ask']]]);

        return 'standard_reply';
    }

    /** Кнопка «Надіслати питання»: чекаємо наступне повідомлення як питання (30 хв). */
    private function handleAsk(array $callback): ?string
    {
        $chatId = (string) ($callback['from']['id'] ?? '');
        $user = User::where('telegram_chat_id', $chatId)->first();
        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id']], $this->token());
        if (! $user) {
            return null;
        }

        Cache::put(self::QUESTION_KEY.$chatId, 1, now()->addMinutes(30));
        app(BotActivity::class)->click($user, 'question', 'ask');
        $this->reply($user, $chatId, 'Напиши своє питання одним повідомленням ✍️');

        return 'ask';
    }

    /** Відповідь бота працівнику, теж зберігається (direction out). */
    private function reply(User $user, string $chatId, string $text, ?array $keyboard = null): void
    {
        $keyboard
            ? $this->telegram->sendWithKeyboard($text, $chatId, $keyboard, $this->token())
            : $this->telegram->send($text, $chatId, $this->token());
        TelegramBotMessage::create(['user_id' => $user->id, 'chat_id' => $chatId, 'direction' => 'out', 'kind' => 'text', 'text' => $text]);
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
        if ($data === 'ask') {
            return $this->handleAsk($callback);
        }
        if (preg_match('/^report:([a-z_]+)$/', $data, $r)) {
            $fromId = (string) ($callback['from']['id'] ?? '');
            $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id']], $this->token());
            if ($asker = User::where('telegram_chat_id', $fromId)->first()) {
                app(OnDemandReports::class)->handleType($asker, $fromId, $r[1]);

                return 'report';
            }

            return null;
        }
        if (preg_match('/^want:([a-z_]+)$/', $data, $w)) {
            return $this->handleFeatureRequest($callback, $w[1]);
        }
        if (! preg_match('/^confirm:(\d+)$/', $data, $m)) {
            return null;
        }

        $user = User::find((int) $m[1]);
        $fromId = (string) ($callback['from']['id'] ?? '');

        // Підтверджувати може лише той, кому надіслано.
        if (! $user || blank($user->telegram_chat_id) || (string) $user->telegram_chat_id !== $fromId) {
            $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'Це повідомлення не для вас'], $this->token());

            return null;
        }

        app(BotActivity::class)->click($user, 'confirmation', 'confirm:'.$user->id);

        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => $callback['id'], 'text' => 'Прийнято ✅'], $this->token());
        // Кнопку прибираємо, щоб не натискали вдруге.
        if (! empty($callback['message']['message_id'])) {
            $this->telegram->call('editMessageReplyMarkup', [
                'chat_id' => $fromId,
                'message_id' => $callback['message']['message_id'],
                'reply_markup' => json_encode(['inline_keyboard' => []]),
            ], $this->token());
        }

        return 'confirmed';
    }
}
