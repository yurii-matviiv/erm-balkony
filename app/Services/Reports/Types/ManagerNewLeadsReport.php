<?php

namespace App\Services\Reports\Types;

use App\Models\Lead;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportType;
use App\Support\CrmLinks;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\TextInput;

/**
 * Менеджеру: його заявки, що висять у «Новий» (конверсія в Google не йде), кнопками на заявку в ERM.
 * Без технічної частини. Немає таких заявок — повідомлення не надсилається.
 */
class ManagerNewLeadsReport implements ReportType
{
    public function label(): string
    {
        return 'Менеджеру: його заявки в статусі «Новий»';
    }

    public function optionFields(): array
    {
        return [
            TextInput::make('options.days')
                ->label('За скільки днів брати заявки')
                ->numeric()->minValue(1)->maxValue(60)
                ->default(10)
                ->required(),
        ];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        if (! $user) {
            return null;
        }

        // Керівник (за розкладом і за запитом з бота): заявки «Новий» усіх менеджерів, окреме повідомлення на менеджера.
        if ($report->option('scope') === 'all' || $user->hasAnyRole(['super_admin', 'Керівник компанії', 'Керівник відділу продажу'])) {
            return $this->buildForAll((int) $report->option('days', 10), $now);
        }

        $days = (int) $report->option('days', 10);
        $leads = Lead::query()
            ->with('client')
            ->where('manager_id', $user->id)
            ->where('status', 'open')
            ->whereIn('stage', Lead::PRE_QUALIFIED_STAGES)
            ->where('created_at', '>=', $now->subDays($days))
            ->orderBy('created_at')
            ->limit(30)
            ->get();

        if ($leads->isEmpty()) {
            return null;
        }

        $name = $this->firstName($user);
        $n = $leads->count();

        $text = implode("\n", [
            '👋 <b>Привіт'.($name ? ", {$name}" : '').'!</b>',
            '',
            "Я помітив, що в тебе <b>{$n} ".$this->leadsWord($n).'</b> у статусі «Новий» за останні '.$days.' днів.',
            '',
            '🙏 Переглянь їх, будь ласка, і обов’язково встанови правильний статус. Тоді я зможу відправити ці конверсії в Google, і до тебе надходитимуть якісніші заявки.',
            '',
            'Кнопка відкриває заявку в ERM 👇',
        ]);

        // Telegram показує текст кнопки в один рядок: дата · номер · клієнт.
        $keyboard = $leads->map(fn (Lead $l) => [[
            'text' => $l->created_at->format('d.m').' · #'.$l->id.' · '.mb_strimwidth($l->client?->full_name ?? 'Без імені', 0, 32, '…'),
            'url' => CrmLinks::lead((int) ($l->legacy_id ?? $l->id)),
        ]])->all();

        return ['text' => $text, 'keyboard' => $keyboard];
    }

    /** Усі заявки в «Новий» за період: повідомлення на менеджера (і окреме для заявок без менеджера). */
    private function buildForAll(int $days, CarbonImmutable $now): ?array
    {
        $leads = Lead::query()
            ->with(['client', 'manager'])
            ->where('status', 'open')
            ->whereIn('stage', Lead::PRE_QUALIFIED_STAGES)
            ->where('created_at', '>=', $now->subDays($days))
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (Lead $l) => $l->manager?->is_active ? $l->manager_id : 0)
            ->sortKeysUsing(fn ($a, $b) => ($a === 0) <=> ($b === 0));

        $messages = [];
        foreach ($leads as $managerId => $group) {
            $manager = $group->first()->manager;
            $who = $managerId === 0 ? 'Без менеджера' : (preg_split('/\s+/', trim((string) $manager?->name))[0] ?: 'Менеджер');
            $n = $group->count();

            $messages[] = [
                'text' => "👤 <b>{$who}</b>: {$n} ".$this->leadsWord($n)." у статусі «Новий» за останні {$days} днів\n\nКнопка відкриває заявку в ERM 👇",
                'keyboard' => $group->take(30)->map(fn (Lead $l) => [[
                    'text' => $l->created_at->format('d.m').' · #'.$l->id.' · '.mb_strimwidth($l->client?->full_name ?? 'Без імені', 0, 32, '…'),
                    'url' => CrmLinks::lead((int) ($l->legacy_id ?? $l->id)),
                ]])->values()->all(),
            ];
        }

        return $messages ? ['messages' => $messages] : null;
    }

    private function firstName(User $user): ?string
    {
        // У базі часто «Прізвище Ім'я По батькові» одним рядком у name.
        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];

        return $parts[1] ?? ($parts[0] ?? null);
    }

    private function leadsWord(int $n): string
    {
        $mod10 = $n % 10;
        $mod100 = $n % 100;

        return match (true) {
            $mod10 === 1 && $mod100 !== 11 => 'заявка',
            $mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14) => 'заявки',
            default => 'заявок',
        };
    }
}
