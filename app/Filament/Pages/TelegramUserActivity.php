<?php

namespace App\Filament\Pages;

use App\Models\TelegramBotEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;

/**
 * Профіль працівника в АІ-помічнику: підключення, остання активність і активність по днях за 10 днів
 * (повідомлень надіслано / натискань). Дані — telegram_bot_events. Відкривається кліком по рядку
 * на сторінці «Підтвердження менеджерів». docs/modules/telegram-reports.md
 */
class TelegramUserActivity extends Page implements HasTable
{
    use InteractsWithTable;

    public const DAYS = 10;

    protected static ?string $slug = 'telegram-activity';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.telegram-user-activity';

    #[Url]
    public ?int $user = null;

    public static function canAccess(): bool
    {
        return ManagerConfirmations::canAccess();
    }

    public function getTitle(): string
    {
        return 'АІ-помічник: '.trim((string) $this->record()?->name);
    }

    public function record(): ?User
    {
        return $this->user ? User::with('roles')->find($this->user) : null;
    }

    /** @return array{messages: int, clicks: int, last_click: ?CarbonImmutable} */
    public function summary(): array
    {
        $q = TelegramBotEvent::query()->where('user_id', $this->user);
        $since = now()->subDays(self::DAYS);
        $last = (clone $q)->where('kind', 'click')->max('created_at');

        return [
            'messages' => (clone $q)->where('kind', 'message')->where('created_at', '>=', $since)->count(),
            'clicks' => (clone $q)->where('kind', 'click')->where('created_at', '>=', $since)->count(),
            'last_click' => $last ? CarbonImmutable::parse($last)->timezone('Europe/Kyiv') : null,
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->days())
            ->paginated(false)
            ->striped()
            ->columns([
                TextColumn::make('day')->label('День'),
                TextColumn::make('messages')->label('Повідомлень'),
                TextColumn::make('clicks')
                    ->label('Натискань')
                    ->badge()
                    ->color(fn (array $record): string => $record['messages'] === 0 ? 'gray' : ($record['clicks'] === 0 ? 'danger' : 'success')),
                TextColumn::make('opened')->label('Що відкривав')->wrap()->placeholder('—'),
            ]);
    }

    /** @return array<string, array<string, mixed>> по днях за Києвом, найновіші вгорі */
    private function days(): array
    {
        $tz = 'Europe/Kyiv';
        $from = CarbonImmutable::now($tz)->startOfDay()->subDays(self::DAYS - 1);
        $events = TelegramBotEvent::query()
            ->where('user_id', $this->user)
            ->where('created_at', '>=', $from->utc())
            ->get(['kind', 'subject', 'created_at'])
            ->groupBy(fn (TelegramBotEvent $e) => $e->created_at->timezone($tz)->format('Y-m-d'));

        $rows = [];
        for ($d = CarbonImmutable::now($tz)->startOfDay(); $d->gte($from); $d = $d->subDay()) {
            $day = $events->get($d->format('Y-m-d'), collect());
            $clicks = $day->where('kind', 'click');
            $rows[$d->format('Y-m-d')] = [
                'day' => $d->format('d.m').' '.$d->locale('uk')->isoFormat('dd'),
                'messages' => $day->where('kind', 'message')->count(),
                'clicks' => $clicks->count(),
                'opened' => $clicks->pluck('subject')->filter()->map(fn ($s) => preg_match('#/(enquiry|order)/(\d+)#', $s, $m) ? ($m[1] === 'order' ? 'замовл. ' : 'заявка ').'#'.$m[2] : $s)->unique()->implode(', '),
            ];
        }

        return $rows;
    }
}
