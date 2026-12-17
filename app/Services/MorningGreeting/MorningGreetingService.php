<?php

namespace App\Services\MorningGreeting;

use App\Models\MorningGreeting;
use App\Services\Ai\AiException;
use App\Services\Ai\AiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ранкове привітання «Помічника БТВ»: ОДИН текст на день для всіх (рішення власника 18.12.2026). docs/modules/morning-greeting.md
 *
 * Розподіл ролей:
 *  - AI (Claude) пише ЛИШЕ бадьоре привітання: настрій, гарний день, легкі розмови, вдалі продажі. Без погоди, чисел, фактів;
 *  - погодну фразу (якщо є що сказати) збирає PHP із перевірених даних MET Norway за шаблоном: точний знак температури,
 *    правильний тип опадів; без даних фрази немає, лишається просто привітання;
 *  - код перевіряє текст AI (довжина, стоп-слова, жодних слів про погоду й чисел, без згадки вихідних, без повтору);
 *    не пройшло з двох спроб або AI недоступний: нейтральне запасне привітання.
 *  - готове привітання зберігається в morning_greetings (одне на дату), решта отримувачів читає його звідти.
 * Тест (compose з persist = false) у базу НЕ пише.
 */
class MorningGreetingService
{
    /** Різниця температури, від якої кажемо «тепліше/холодніше» (лише за вчорашнім збереженим прогнозом). */
    private const NOTABLE_DELTA = 4;

    /** Світлі свята з постійною датою (місяць-день). Рухомі й сумні дати сюди не входять. */
    private const HOLIDAYS = [
        '01-01' => 'Новий рік', '02-14' => 'День Святого Валентина', '03-08' => 'Міжнародний жіночий день',
        '03-14' => 'День числа Пі', '03-20' => 'Міжнародний день щастя', '04-01' => 'День сміху',
        '04-22' => 'День Землі', '05-15' => 'Міжнародний день родини', '06-01' => 'Міжнародний день захисту дітей',
        '10-01' => 'Міжнародний день музики', '11-13' => 'Всесвітній день доброти', '11-21' => 'Всесвітній день привітань',
        '12-06' => 'День Святого Миколая', '12-25' => 'Різдво', '12-31' => 'Переддень Нового року',
    ];

    /** Запасні привітання, коли AI недоступний або текст не пройшов перевірку. */
    private const FALLBACKS = [
        'Доброго ранку! ☀️ Бадьорого настрою, гарного дня й багато вдалих продажів!',
        'З добрим ранком, колеги! 🚀 Нехай день пройде легко, а продажі будуть вдалими!',
        'Доброго ранку! 😊 Заряджаймося енергією: гарного дня і приємних розмов!',
        'Гарного ранку всім! ☕ Нехай сьогодні все складається якнайкраще!',
    ];

    /** Корені слів, яких у привітанні бути не може (перевірка в коді, окремо від AI). */
    private const STOP_STEMS = [
        'війн', 'росі', 'росій', 'москов', 'москал', 'путін', 'кремл', ' рф', 'обстр', 'ракет', 'вибух', 'тривог', 'окупан',
        'загин', 'смерт', 'помер', 'вбив', 'жертв', 'поранен', 'хвороб', 'вірус', 'політик', 'виборч', 'санкці', 'мобіліз',
        'заяв', 'дзвін', 'дзвон', 'штраф', 'звільн', 'борг', 'кредит', 'недодзвон', 'пропущен', 'вихідн', 'http', 'www', '.ua', '.com',
    ];

    /** Слова про погоду й порівняння температур: текст AI їх містити не може, погоду додає лише PHP зі своїх даних. */
    private const WEATHER_STEMS = [
        'погод', 'дощ', 'сніг', 'мороз', 'температур', 'градус', '°', 'опад', 'спек', 'вітер', 'вітр', 'мряк', 'злив', 'ожеледиц',
        'ожеледь', 'парасол', 'туман', 'заметіл', 'хуртовин', 'відлиг', 'тепліш', 'холодніш', 'потепл', 'похолод', 'учора', 'вчора', 'порівня',
    ];

    /**
     * Бюджет часу на ВСЮ генерацію (погода + запити AI): не більше 25 с. Найгірший випадок: останній запит стартує до
     * кінця бюджету й триває до таймауту AI (не більше 60 с за AnthropicProvider) = 85 с < замок 90 с. Тому той, хто чекає
     * замок (до 85 с), завжди дочекається готового запису і не створює текст паралельно.
     */
    public const GENERATION_BUDGET_SECONDS = 25;

    public const LOCK_TTL_SECONDS = 90;

    public const LOCK_WAIT_SECONDS = 85;

    public function __construct(private AiGateway $ai, private WeatherForecast $weather) {}

    /** Привітання на день: беремо збережене, інакше створюємо (під замком, щоб кілька одержувачів не запускали AI одночасно). */
    public function forDay(CarbonImmutable $day): MorningGreeting
    {
        $date = $day->setTimezone('Europe/Kyiv')->format('Y-m-d');

        if ($row = MorningGreeting::query()->whereDate('date', $date)->first()) {
            return $row;
        }

        return Cache::lock('morning-greeting:'.$date, self::LOCK_TTL_SECONDS)->block(self::LOCK_WAIT_SECONDS, function () use ($day, $date) {
            if ($row = MorningGreeting::query()->whereDate('date', $date)->first()) {
                return $row;
            }

            $data = $this->compose($day, persist: true);

            try {
                return MorningGreeting::create($data + ['date' => $date]);
            } catch (QueryException) {
                return MorningGreeting::query()->whereDate('date', $date)->firstOrFail();
            }
        });
    }

    /**
     * Складає привітання. $persist = false: тест, у базу нічого не пишеться (але «пам'ять» для різноманітності читається).
     * Поле facts: weather (прогноз дня, завтра порівняємо), weather_phrase (готова фраза від PHP або null).
     *
     * @return array{text: string, topic: string, status: string, facts: array, model: ?string, input_tokens: ?int, output_tokens: ?int}
     */
    public function compose(CarbonImmutable $day, bool $persist = false): array
    {
        $local = $day->setTimezone('Europe/Kyiv');
        $deadline = $this->clock() + self::GENERATION_BUDGET_SECONDS;
        $recent = $this->recentGreetings($local);

        $weather = null;
        try {
            $weather = $this->weather->forDay($local);
        } catch (Throwable $e) {
            Log::warning('Ранкове привітання: прогноз погоди не отримано', ['error' => $e->getMessage()]);
        }

        // Фраза про погоду: лише з перевірених даних MET Norway, інакше її немає.
        $phrase = $weather ? $this->weatherPhrase($weather, $recent, $local) : null;
        $facts = ['weather' => $weather, 'weather_phrase' => $phrase, 'attribution' => $phrase !== null];

        $holiday = self::HOLIDAYS[$local->format('m-d')] ?? null;
        $topic = $holiday ? 'holiday' : 'greeting';

        $context = [
            'task' => $holiday
                ? 'Тепло привітай команду зі святом: '.$holiday.'. Коротко й щиро, додай побажання гарного дня.'
                : 'Задай бадьорий настрій на день: побажай гарного дня, легких розмов або вдалих продажів.',
            'holiday' => $holiday,
            'recent' => $recent->pluck('text')->all(),
        ];

        $model = $in = $out = null;
        try {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                if ($this->clock() >= $deadline) {
                    break;
                }
                $written = $this->ai->runSystem('morning.greeting', $context);
                $model = $written['model'];
                $in += (int) $written['input_tokens'];
                $out += (int) $written['output_tokens'];
                $text = $written['data']['text'];

                if ($this->violation($text) === null && ! $this->isRepeat($text, $recent->pluck('text')->all())) {
                    return ['text' => $text, 'topic' => $topic, 'status' => 'ready', 'facts' => $facts, 'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out];
                }
            }
        } catch (AiException $e) {
            Log::warning('Ранкове привітання: AI недоступний, запасний текст', ['error' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::error('Ранкове привітання: помилка, запасний текст', ['error' => $e->getMessage()]);
        }

        return [
            'text' => $this->fallback($local),
            'topic' => 'fallback', 'status' => 'fallback', 'facts' => $facts,
            'model' => $model, 'input_tokens' => $in, 'output_tokens' => $out,
        ];
    }

    /**
     * Остаточний текст привітання для відправки: якщо збережений текст порушує перевірки в коді, замість нього
     * нейтральне привітання. Не залежить від AI. Використовує звіт безпосередньо перед відправкою.
     */
    public function safeText(MorningGreeting $g): string
    {
        $date = CarbonImmutable::parse($g->date);

        if ($g->status === 'fallback' && in_array($g->text, self::FALLBACKS, true)) {
            return $g->text;
        }

        if ($this->violation((string) $g->text) !== null) {
            Log::warning('Ранкове привітання: збережений текст не пройшов остаточну перевірку, іде нейтральний', ['date' => (string) $g->date]);

            return $this->fallback($date);
        }

        return $g->text;
    }

    /**
     * Погодна фраза з перевірених даних, за шаблоном (AI до неї не торкається). Повертає null, якщо казати нічого:
     * опади, мороз (≤ −5), спека (≥ 27) або різниця ≥ 4 °C із прогнозом за ТОЧНУ вчорашню дату на той самий час (полудень).
     */
    public function weatherPhrase(array $w, $recent, CarbonImmutable $local): ?string
    {
        if (! isset($w['midday_c']) || ! is_numeric($w['midday_c'])) {
            return null;
        }

        $t = (int) $w['midday_c'];
        $parts = [];

        $precip = $w['precip'] ?? null;
        if (is_array($precip) && isset($precip['type'])) {
            $type = (string) $precip['type'];
            $when = ! empty($precip['from']) && ! empty($precip['to']) ? ' (приблизно з '.$precip['from'].' до '.$precip['to'].')' : '';
            $parts[] = match ($type) {
                'дощ' => "🌧️ Сьогодні в Києві очікується дощ{$when}, візьміть парасольку ☔",
                'сніг' => "❄️ Сьогодні в Києві очікується сніг{$when}, вдягайтеся по погоді",
                'дощ зі снігом' => "🌨️ Сьогодні в Києві очікується дощ зі снігом{$when}, вдягайтеся по погоді",
                default => null,
            };
            $parts = array_values(array_filter($parts));
        }

        if ($t <= -5) {
            $parts[] = '🥶 Удень близько '.$this->signed($t).' °C';
        } elseif ($t >= 27) {
            $parts[] = '☀️ Удень близько '.$this->signed($t).' °C, пийте більше води 💧';
        }

        $prev = $recent->first(fn ($r) => $r->date->isSameDay($local->subDay()) && isset($r->facts['weather']['midday_c']));
        if ($prev) {
            $delta = $t - (int) $prev->facts['weather']['midday_c'];
            if (abs($delta) >= self::NOTABLE_DELTA) {
                $parts[] = 'Удень приблизно на '.abs($delta).' °C '.($delta > 0 ? 'тепліше' : 'холодніше').', ніж було за вчорашнім прогнозом';
            }
        }

        return $parts === [] ? null : implode('. ', $parts).'.';
    }

    /** Температура з точним знаком: +6, −6 (мінус «−» U+2212), 0. */
    private function signed(int $t): string
    {
        return $t > 0 ? '+'.$t : ($t < 0 ? '−'.abs($t) : '0');
    }

    private function fallback(CarbonImmutable $d): string
    {
        return self::FALLBACKS[(int) $d->format('z') % count(self::FALLBACKS)];
    }

    /** Останні 10 збережених привітань до цієї дати («пам'ять»); окремий метод, щоб тести не залежали від бази. */
    protected function recentGreetings(CarbonImmutable $local)
    {
        return MorningGreeting::query()->whereDate('date', '<', $local->format('Y-m-d'))->orderByDesc('date')->limit(10)->get();
    }

    /** Поточний час у секундах (окремий метод, щоб тести могли керувати бюджетом часу). */
    protected function clock(): float
    {
        return microtime(true);
    }

    /**
     * Перевірки тексту AI в коді, незалежні від будь-якого вердикту AI. Повертає причину порушення або null:
     * довжина; стоп-слова, посилання, вихідні; будь-які слова про погоду й порівняння; жодних цифр.
     */
    protected function violation(string $text): ?string
    {
        if (mb_strlen($text) > 300) {
            return 'довжина';
        }

        $lower = mb_strtolower($text);
        foreach ([...self::STOP_STEMS, ...self::WEATHER_STEMS] as $stem) {
            if (str_contains($lower, $stem)) {
                return 'заборонене слово: '.$stem;
            }
        }

        if (preg_match('/\d/u', $text)) {
            return 'цифри';
        }

        return null;
    }

    private function isRepeat(string $text, array $recent): bool
    {
        $lower = mb_strtolower($text);
        foreach ($recent as $old) {
            if (mb_strtolower(trim((string) $old)) === $lower) {
                return true;
            }
        }

        return false;
    }
}
