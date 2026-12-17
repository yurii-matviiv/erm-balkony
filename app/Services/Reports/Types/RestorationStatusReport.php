<?php

namespace App\Services\Reports\Types;

use App\Models\Lead;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportType;
use App\Support\CrmLinks;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Collection;

/**
 * «АІ-помічник з заявками»: нагадування менеджеру вказати, чи йде заявка по програмі «єВідновлення» (рішення власника
 * 17.12.2026). Окремий звіт зі СВОЇМ розкладом (12:00 і 16:00 за Києвом), бо іде списком, а не по одній заявці.
 *
 * Спрацьовує, коли в заявці поле «Програма єВідновлення» не заповнене (leads.is_restoration_program IS NULL: «не вказано»).
 * «Ні» (0) і «Так» (1) вважаються відповіддю, тож щойно менеджер вибрала значення, заявка зникає зі списку сама:
 * нагадувати про неї більше не треба (окремої таблиці «що вже нагадували» не ведемо).
 *
 * Які заявки: закріплені за менеджером, без типів замовлення, які помічник ігнорує (ManagerHintsReport::leads()),
 * створені за останні `days` днів, у робочих статусах: Прийнято, В роботі, Кваліфікація, На потім, Замір.
 * Не беремо Новий (менеджер ще не почала), Скасовано, Нецільовий, Інше місто, Пропущено: там питати про програму рано чи нема сенсу.
 *
 * Повідомлення менеджеру: два. Перше вступ («Вибач, що відволікаю…») з кількістю заявок і проханням, друге список заявок з кнопками.
 * Керівнику: розмовний формат (привітання і окреме повідомлення на кожного менеджера).
 * Кнопки ведуть у СТАРУ CRM, поки менеджери там (CrmLinks); перехід на нову ERM: docs/modules/ai-assistant.md.
 */
class RestorationStatusReport implements ReportType
{
    /** Статуси (leads.legacy_status), у яких питаємо про програму. */
    public const STATUSES = ['accepted', 'processing', 'qualification', 'for_later', 'zamir'];

    /** Скільки заявок показуємо в списку (решта: «та ще N»). Ліміт Telegram: 4096 символів у тексті. */
    private const LIST_LIMIT = 10;

    public function label(): string
    {
        return 'Менеджеру: вказати статус програми «єВідновлення» (АІ-помічник)';
    }

    /** Опис для сторінки «Telegram → Помічник по заявках». */
    public static function catalog(): array
    {
        return [
            'title' => 'Не вказано, чи є програма «єВідновлення»',
            'checks' => [
                'Заявка закріплена за менеджером, у статусі «Прийнято», «В роботі», «Кваліфікація», «На потім» або «Замір».',
                'У заявці поле «Програма єВідновлення» не заповнене (не обрано ні «так», ні «ні»).',
                'Заявку створено за останні N днів (N задається у звіті, зараз 10).',
            ],
            'why' => 'Від програми залежать і оплата, і документи, і аналітика. Поки поле порожнє, ми не знаємо, як вести заявку. Менеджер вибирає значення за 2 секунди, і заявка зникає зі списку: повторно про неї не нагадуємо.',
        ];
    }

    public function optionFields(): array
    {
        return [
            TextInput::make('options.days')
                ->label('За скільки днів брати заявки')
                ->numeric()->minValue(1)->maxValue(60)
                ->default(10)
                ->required(),
            Toggle::make('options.workdays_only')
                ->label('Лише в робочий час компанії (пн–пт 10–18, сб 10–15)')
                ->default(true),
            Toggle::make('options.test_header')
                ->label('ТИМЧАСОВО: рядок «Тест · для менеджера» зверху (лише для перевірки)')
                ->default(false),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        if (! $user) {
            return null;
        }

        $hints = app(ManagerHintsReport::class);

        if ($report->option('workdays_only', true) && ! $hints->isWorkingTime($now)) {
            return null;
        }

        $leads = $hints->leads()
            ->where('status', 'open')
            ->whereIn('legacy_status', self::STATUSES)
            ->whereNull('is_restoration_program')
            ->where('created_at', '>=', $now->subDays((int) $report->option('days', 10)))
            ->orderByDesc('created_at')
            ->get();

        $testHeader = (bool) $report->option('test_header', false);

        if ($report->option('scope') === 'all' || $user->hasAnyRole(['super_admin', 'Керівник компанії', 'Керівник відділу продажу'])) {
            return $this->forSupervisor($hints, $user, $leads, $testHeader);
        }

        $mine = $leads->where('manager_id', $user->id)->values();
        if ($mine->isEmpty()) {
            return null;
        }

        $head = $testHeader ? ['🧪 <i>Тест · для менеджера: '.e((string) $user->name).'</i>', ''] : [];
        $count = $mine->count();

        $greeting = array_merge($head, [
            '🙏 <b>Вибач, що відволікаю.</b> Але щоб я міг покращувати якість заявок, мені знову потрібна твоя допомога.',
            '',
            'Переглянув твої заявки:',
            '',
            // Суть проблеми окремим виділеним рядком (як у інших правилах помічника): видно з першого погляду.
            '⚠️ <b>В '.$this->leadsPhrase($count).' не вказано, чи це програма «єВідновлення».</b>',
            '',
            'Зміни, будь ласка, щоб я знав, як вести заявки далі. Щойно ти обереш значення (так чи ні), я більше не нагадуватиму про них.',
        ]);

        return ['messages' => [
            ['text' => implode("\n", $greeting), 'keyboard' => [], 'no_tracking' => true],
            $this->listMessage($mine, ['Заявки, які треба оновити 👇'], ''),
        ]];
    }

    /**
     * Керівнику (ЗРАЗОК формату, 17.12.2026): розмова, а не службова довідка. Перше повідомлення привітання, далі
     * окреме повідомлення на кожного менеджера: хто, що не так (жирним), що менеджеру вже написано, кнопки на заявки.
     */
    private function forSupervisor(ManagerHintsReport $hints, User $supervisor, Collection $leads, bool $testHeader): ?array
    {
        $groups = $leads->filter(fn (Lead $l) => $l->manager_id)->groupBy('manager_id')
            ->sortBy(fn (Collection $g) => (string) $g->first()->manager?->name);

        if ($groups->isEmpty()) {
            return null;
        }

        $head = $testHeader ? ['🧪 <i>Тест · для керівника: '.e((string) $supervisor->name).'</i>', ''] : [];
        $name = $hints->vocative($hints->firstName($supervisor));

        $messages = [[
            'text' => implode("\n", array_merge($head, [
                '👋 <b>Привіт'.($name ? ', '.e($name) : '').'!</b>',
                '',
                'Переглянув заявки менеджерів і помітив, що в декого не вказано, чи це програма «єВідновлення». Нижче по кожному менеджеру.',
            ])),
            'keyboard' => [],
            'no_tracking' => true,
        ]];

        foreach ($groups as $group) {
            $lines = array_merge($head, [
                '👥 <b>'.e($hints->displayName($group->first()->manager)).'</b>',
                '',
                '⚠️ <b>В '.$this->leadsPhrase($group->count()).' не вказано, чи це програма «єВідновлення».</b>',
                '',
                'Їй я вже написав, щоб вона це виправила.',
            ]);

            $messages[] = $this->listMessage($group->values(), $lines, '');
        }

        return ['messages' => $messages];
    }

    /** Повідомлення зі списком заявок (до LIST_LIMIT, решта «та ще N») і кнопками. */
    private function listMessage(Collection $leads, array $lines, string $footer): array
    {
        $shown = $leads->take(self::LIST_LIMIT);

        // Список лише кнопками (рішення власника 17.12.2026): у тексті заявки не дублюємо.
        if ($footer !== '') {
            $lines[] = '';
            $lines[] = $footer;
        }

        if ($leads->count() > $shown->count()) {
            $lines[] = '';
            $lines[] = 'Показано '.$shown->count().', та ще '.($leads->count() - $shown->count()).': вони з\'являться після оновлення цих.';
        }

        // Посилання: ЗАРАЗ у СТАРУ CRM (менеджери працюють там), формує CrmLinks. Після переходу на нову ERM змінюється
        // лише CrmLinks, тут нічого міняти не треба (крім id: тоді замість legacy_id потрібен $l->id). docs/modules/ai-assistant.md
        $keyboard = $shown->map(fn (Lead $l) => [[
            'text' => $l->created_at->format('d.m').' · #'.$l->id.' · '.mb_strimwidth($l->client?->full_name ?? 'Без імені', 0, 24, '…'),
            'url' => CrmLinks::lead((int) ($l->legacy_id ?? $l->id)),
        ]])->values()->all();

        return ['text' => implode("\n", $lines), 'keyboard' => $keyboard, 'no_tracking' => true];
    }

    /** 1 → «1 заявці», 2 → «2 заявках» (місцевий відмінок: «в 3 заявках»). */
    private function leadsPhrase(int $n): string
    {
        return $n.' '.(($n % 10 === 1 && $n % 100 !== 11) ? 'заявці' : 'заявках');
    }
}
