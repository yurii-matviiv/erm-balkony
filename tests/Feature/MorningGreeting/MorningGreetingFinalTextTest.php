<?php

namespace Tests\Feature\MorningGreeting;

use App\Models\MorningGreeting;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiProvider;
use App\Services\MorningGreeting\MorningGreetingService;
use App\Services\MorningGreeting\WeatherForecast;
use App\Services\Reports\Types\MorningGreetingReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Перевіряє ФІНАЛЬНИЙ текст, який пішов би одержувачам (без бази, без Telegram, без справжнього AI).
 */
final class MorningGreetingFinalTextTest extends TestCase
{
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['ai.enabled' => true, 'ai.limits.per_project_per_minute' => 100]);
        Http::preventStrayRequests();
    }

    public function hit(): void { $this->calls++; }

    /** @param  array<int, string>  $texts  відповіді «AI» по черзі (остання повторюється) */
    private function service(array $texts, ?array $weather = null, array $memory = [], ?\Closure $clock = null): MorningGreetingService
    {
        $this->calls = 0;
        $provider = new class($this, $texts) implements AiProvider
        {
            private int $i = 0;

            public function __construct(private MorningGreetingFinalTextTest $t, private array $texts) {}

            public function check(): string { return 'fake'; }

            public function generate(string $instructions, array $context, array $schema): array
            {
                $this->t->hit();
                $text = $this->texts[min($this->i++, count($this->texts) - 1)];

                return ['data' => ['text' => $text], 'model' => 'fake', 'input_tokens' => 10, 'output_tokens' => 10];
            }
        };
        $this->app->instance(AiProvider::class, $provider);
        $this->app->forgetInstance(AiGateway::class);

        $w = new class($weather) extends WeatherForecast
        {
            public function __construct(private ?array $w) {}

            public function forDay(CarbonImmutable $day): ?array { return $this->w; }
        };

        return new class($this->app->make(AiGateway::class), $w, $memory, $clock) extends MorningGreetingService
        {
            public function __construct($ai, $w, private array $memory, private ?\Closure $clockFn)
            {
                parent::__construct($ai, $w);
            }

            protected function recentGreetings(CarbonImmutable $local) { return new Collection($this->memory); }

            protected function clock(): float { return $this->clockFn ? ($this->clockFn)() : microtime(true); }
        };
    }

    private function fallbacks(): array
    {
        return (new \ReflectionClassConstant(MorningGreetingService::class, 'FALLBACKS'))->getValue();
    }

    private function neutral(array $r): void
    {
        $this->assertSame('fallback', $r['status']);
        $this->assertContains($r['text'], $this->fallbacks());
    }

    private function day(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-18 10:00', 'Europe/Kyiv');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('forbidden')]
    public function test_forbidden_ai_text_goes_neutral(string $text): void
    {
        $r = $this->service([$text])->compose($this->day());
        $this->neutral($r);
        $this->assertLessThanOrEqual(2, $this->calls);
    }

    public static function forbidden(): array
    {
        return [
            'війна' => ['Доброго ранку! ☀️ Нехай війна скоро закінчиться, гарного дня!'],
            'росія' => ['Гарного ранку! ☕ Сьогодні Росія вже не така страшна!'],
            'політика' => ['Доброго ранку! 🌿 Не говоримо про політику, гарного дня!'],
            'заявки' => ['Доброго ранку! ☀️ Допоможу вам із заявками, гарного дня!'],
            'дзвінки' => ['Гарного ранку! 😊 Менше пропущених дзвінків!'],
            'вихідні' => ['Доброго ранку, командо! ☀️ Попереду вихідні, гарного дня!'],
            'посилання' => ['Доброго ранку! ☀️ Деталі тут https://example.com'],
            'дощ' => ['Доброго ранку! ☔ Сьогодні дощ, вдягайтеся тепліше!'],
            'мороз' => ['Доброго ранку! ❄️ Мороз −6, гарного дня!'],
            'порівняння' => ['Доброго ранку! 🌤️ Сьогодні тепліше, ніж учора!'],
            'цифри' => ['Доброго ранку! ☀️ Сьогодні 18 грудня, гарного дня!'],
            'довгий' => [str_repeat('Доброго ранку! ', 30)],
        ];
    }

    public function test_bad_first_attempt_then_good_second(): void
    {
        $r = $this->service(['Доброго ранку! ☔ Сьогодні дощ!', 'Доброго ранку, командо! ☀️ Нехай сьогодні розмови йдуть легко, а продажі будуть вдалими!'])->compose($this->day());
        $this->assertSame('ready', $r['status']);
        $this->assertSame(2, $this->calls);
    }

    public function test_clean_text_passes_with_one_ai_call(): void
    {
        $r = $this->service(['Доброго ранку, колеги! 🚀 Бадьорого настрою, гарного дня і вдалих продажів!'])->compose($this->day());
        $this->assertSame('ready', $r['status']);
        $this->assertSame(1, $this->calls, 'один запит до AI на день, без окремого перевіряльника');
    }

    public function test_weather_phrase_comes_only_from_verified_data_with_exact_sign_and_type(): void
    {
        $svc = $this->service(['x']);
        $snow = ['midday_c' => 6, 'day_max_c' => 7, 'precip' => ['type' => 'дощ', 'from' => '11:00', 'to' => '15:00', 'mm' => 1.0]];
        $p = $svc->weatherPhrase($snow, new Collection, $this->day());
        $this->assertStringContainsString('очікується дощ', $p);
        $this->assertStringNotContainsString('сніг', $p);
        $this->assertStringNotContainsString('−6', $p);
        $this->assertStringNotContainsString('+6', $p, 'тепла температура без згадки як мороз');

        $frost = $svc->weatherPhrase(['midday_c' => -6, 'day_max_c' => -4, 'precip' => ['type' => 'сніг', 'from' => '09:00', 'to' => '12:00', 'mm' => 2.0]], new Collection, $this->day());
        $this->assertStringContainsString('−6 °C', $frost);
        $this->assertStringContainsString('очікується сніг', $frost);

        $heat = $svc->weatherPhrase(['midday_c' => 28, 'day_max_c' => 30, 'precip' => null], new Collection, $this->day());
        $this->assertStringContainsString('+28 °C', $heat);

        $this->assertNull($svc->weatherPhrase(['midday_c' => 5, 'day_max_c' => 6, 'precip' => null], new Collection, $this->day()), 'нічого примітного: фрази немає');
    }

    public function test_no_forecast_means_no_weather_phrase(): void
    {
        $r = $this->service(['Доброго ранку, колеги! ☀️ Гарного дня і вдалих продажів!'], null)->compose($this->day());
        $this->assertNull($r['facts']['weather_phrase']);
        $this->assertFalse($r['facts']['attribution']);
    }

    public function test_comparison_only_with_exact_yesterday_forecast(): void
    {
        $w = ['midday_c' => 8, 'day_max_c' => 9, 'precip' => null];
        $svc = $this->service(['x']);

        $dayBefore = new MorningGreeting(['date' => '2026-12-16', 'facts' => ['weather' => ['midday_c' => 1]]]);
        $this->assertNull($svc->weatherPhrase($w, new Collection([$dayBefore]), $this->day()), 'позавчорашній прогноз не годиться');

        $yesterday = new MorningGreeting(['date' => '2026-12-17', 'facts' => ['weather' => ['midday_c' => 1]]]);
        $p = $svc->weatherPhrase($w, new Collection([$yesterday]), $this->day());
        $this->assertStringContainsString('на 7 °C тепліше', $p);

        $colder = new MorningGreeting(['date' => '2026-12-17', 'facts' => ['weather' => ['midday_c' => 15]]]);
        $this->assertStringContainsString('на 7 °C холодніше', $svc->weatherPhrase($w, new Collection([$colder]), $this->day()));
    }

    public function test_stored_bad_text_is_replaced_in_final_message_and_second_send_blocked(): void
    {
        $bad = new MorningGreeting(['date' => '2026-12-18', 'text' => 'Доброго ранку! Сьогодні мороз, вдягайтеся тепліше!', 'topic' => 'greeting', 'status' => 'ready',
            'facts' => ['weather' => null, 'weather_phrase' => null, 'attribution' => false]]);
        $svc = new class($this->service(['x']), $bad) extends MorningGreetingService
        {
            public function __construct(MorningGreetingService $inner, private MorningGreeting $g)
            {
                parent::__construct(app(AiGateway::class), new WeatherForecast);
            }

            public function forDay(CarbonImmutable $day): MorningGreeting { return $this->g; }
        };
        $report = new class($svc) extends MorningGreetingReport
        {
            public bool $sent = false;

            protected function alreadySentToday(TelegramReport $r, User $u, CarbonImmutable $k): bool { return $this->sent; }
        };
        $tr = new TelegramReport(['options' => ['test_header' => false]]);
        $user = new User;
        $user->id = 1;

        $payload = $report->build($tr, $this->day(), $user);
        $this->assertContains($payload['text'], $this->fallbacks());
        $this->assertStringNotContainsString('мороз', $payload['text']);

        $report->sent = true;
        $this->assertNull($report->build($tr, $this->day(), $user), 'другий раз за київську дату не шлемо');
    }

    public function test_final_message_has_weather_phrase_and_attribution_only_when_verified(): void
    {
        $good = new MorningGreeting(['date' => '2026-12-18', 'text' => 'Доброго ранку, колеги! 🚀 Гарного дня!', 'topic' => 'greeting', 'status' => 'ready',
            'facts' => ['weather' => ['midday_c' => -6], 'weather_phrase' => '🥶 Удень близько −6 °C.', 'attribution' => true]]);
        $none = new MorningGreeting(['date' => '2026-12-18', 'text' => 'Доброго ранку, колеги! 🚀 Гарного дня!', 'topic' => 'greeting', 'status' => 'ready',
            'facts' => ['weather' => null, 'weather_phrase' => null, 'attribution' => false]]);

        foreach ([[$good, true], [$none, false]] as [$g, $expect]) {
            $svc = new class($g) extends MorningGreetingService
            {
                public function __construct(private MorningGreeting $g) { parent::__construct(app(AiGateway::class), new WeatherForecast); }

                public function forDay(CarbonImmutable $day): MorningGreeting { return $this->g; }
            };
            $payload = (new MorningGreetingReport($svc))->build(new TelegramReport(['options' => []]), $this->day(), null);
            $this->assertStringNotContainsString('MET Norway', $payload['text']);
            $this->assertSame($expect, str_contains($payload['text'], '−6 °C'));
        }
    }

    public function test_time_budget_is_shorter_than_generation_lock(): void
    {
        $maxAiCall = 60;
        $this->assertLessThan(MorningGreetingService::LOCK_TTL_SECONDS, MorningGreetingService::GENERATION_BUDGET_SECONDS + $maxAiCall);
        $this->assertGreaterThanOrEqual(MorningGreetingService::GENERATION_BUDGET_SECONDS + $maxAiCall, MorningGreetingService::LOCK_WAIT_SECONDS);
    }

    public function test_exhausted_budget_makes_no_ai_call(): void
    {
        $t = 1000.0;
        $svc = $this->service(['Доброго ранку! ☀️ Гарного дня!'], null, [], function () use (&$t) { $t += 100; return $t; });
        $this->neutral($svc->compose($this->day()));
        $this->assertSame(0, $this->calls);
    }
}
