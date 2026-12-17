<?php

namespace App\Filament\Resources;

use App\Filament\Resources\TelegramReportResource\Pages\ListTelegramReports;
use App\Models\TelegramReport;
use App\Services\Reports\ReportDispatcher;
use App\Services\Reports\ReportRegistry;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

/**
 * Звіти в Telegram: який звіт, кому (посади і/або люди), коли. Розсилає reports:dispatch ботом ERM в особисті чати.
 * Модальний ресурс (як VacancyResource). docs/modules/telegram-reports.md
 */
class TelegramReportResource extends Resource
{
    protected static ?string $model = TelegramReport::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-bottom-center-text';

    protected static string|\UnitEnum|null $navigationGroup = 'Налаштування';

    // Відкривається зі сторінки «Telegram» (TelegramHub), у бічному меню окремого пункту немає.
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Звіти в Telegram';

    protected static ?string $modelLabel = 'звіт';

    protected static ?string $pluralModelLabel = 'звіти в Telegram';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Назва')->required()->maxLength(255)->columnSpanFull(),

            Select::make('type')
                ->label('Звіт')
                ->options(ReportRegistry::options())
                ->required()
                ->live(),

            Toggle::make('enabled')->label('Увімкнено')->default(true)->inline(false),

            Group::make(fn (Get $get) => ReportRegistry::make((string) $get('type'))?->optionFields() ?? [])
                ->columnSpanFull(),

            Select::make('positions')
                ->label('Кому: посади')
                ->relationship('positions', 'name')
                ->multiple()->preload()
                ->helperText('Отримують усі активні працівники з цими посадами, які підключили бот «АІ-помічник БТВ».'),

            Select::make('users')
                ->label('Кому: окремі люди')
                ->relationship('users', 'name')
                ->multiple()->preload()->searchable()
                ->helperText('Додатково до посад.'),

            TagsInput::make('times')
                ->label('Коли (час, кілька разів на день)')
                ->placeholder('08:00')
                ->nestedRecursiveRules(['regex:/^([01]?\d|2[0-3]):[0-5]\d$/'])
                ->required(),

            Select::make('timezone')
                ->label('Часовий пояс')
                ->options(['Europe/Kyiv' => 'Київ', 'Europe/Oslo' => 'Осло'])
                ->default('Europe/Kyiv')
                ->required(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Звіт')->wrap(),
                TextColumn::make('recipients_label')
                    ->label('Кому')
                    ->state(fn (TelegramReport $r) => $r->positions->pluck('name')->merge($r->users->pluck('name'))->implode(', ') ?: '—')
                    ->description(function (TelegramReport $r) {
                        $all = $r->recipients();
                        $linked = $all->whereNotNull('telegram_chat_id');

                        return "Підключили бот: {$linked->count()} з {$all->count()}"
                            .($linked->isNotEmpty() ? ' ('.$linked->pluck('name')->map(fn ($n) => trim($n))->implode(', ').')' : '');
                    })
                    ->wrap(),
                // Час відправки редагується прямо в таблиці: кілька через кому («09:00, 15:00»).
                TextInputColumn::make('times')
                    ->label('Коли (час через кому)')
                    ->state(fn (TelegramReport $r) => implode(', ', (array) $r->times))
                    ->rules(['required', 'regex:/^\s*([01]?\d|2[0-3]):[0-5]\d(\s*,\s*([01]?\d|2[0-3]):[0-5]\d)*\s*$/'])
                    ->updateStateUsing(function (TelegramReport $record, ?string $state) {
                        $times = collect(explode(',', (string) $state))->map(fn ($t) => trim($t))->filter()
                            ->map(fn ($t) => str_pad($t, 5, '0', STR_PAD_LEFT))->unique()->sort()->values()->all();
                        $record->update(['times' => $times]);

                        return implode(', ', $times);
                    })
                    ->width('11rem'),
                SelectColumn::make('timezone')
                    ->label('Часовий пояс')
                    ->options(['Europe/Kyiv' => 'Київ', 'Europe/Oslo' => 'Осло'])
                    ->selectablePlaceholder(false),
                ToggleColumn::make('enabled')->label('Увімкнено'),
                TextColumn::make('last_send')
                    ->label('Остання відправка')
                    ->state(function (TelegramReport $r) {
                        $last = $r->sends()->latest('id')->first();
                        if (! $last) {
                            return 'Ще не відправлявся';
                        }
                        $at = $last->created_at->timezone('Europe/Kyiv')->format('d.m H:i');
                        $rows = $r->sends()->where('created_at', '>=', $last->created_at->subMinute())->get();

                        return "{$at} (Київ): доставлено {$rows->where('status', 'sent')->count()}"
                            .($rows->where('status', '!=', 'sent')->isNotEmpty() ? ', не доставлено '.$rows->where('status', '!=', 'sent')->count() : '');
                    })
                    ->description(fn (TelegramReport $r) => $r->sends()->latest('id')->whereNotNull('error')->first()?->error)
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('test')
                    ->label('Тест мені')
                    ->icon('heroicon-o-paper-airplane')
                    ->action(function (TelegramReport $record) {
                        $me = Auth::user();
                        if (blank($me?->telegram_chat_id)) {
                            Notification::make()->title('Ви не підключили бот «АІ-помічник БТВ»')->body('Підключіться на сторінці «Підтвердження менеджерів».')->warning()->send();

                            return;
                        }
                        $ok = app(ReportDispatcher::class)->send($record, CarbonImmutable::now(), 'test', null, collect([$me]));
                        Notification::make()->title($ok ? 'Тест надіслано вам у Telegram' : 'Не вдалося надіслати')->{$ok ? 'success' : 'danger'}()->send();
                    }),
                Action::make('sendNow')
                    ->label('Надіслати зараз усім')
                    ->icon('heroicon-o-megaphone')
                    ->requiresConfirmation()
                    ->modalDescription('Звіт піде всім одержувачам цього звіту, які підключили бот «АІ-помічник БТВ».')
                    ->action(function (TelegramReport $record) {
                        $n = app(ReportDispatcher::class)->send($record, CarbonImmutable::now(), 'manual');
                        Notification::make()->title("Надіслано: {$n}")->{$n > 0 ? 'success' : 'warning'}()->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->emptyStateHeading('Звітів ще немає')
            ->emptyStateDescription('Додайте звіт: що слати, кому (посади або люди) і коли.');
    }

    public static function getPages(): array
    {
        return ['index' => ListTelegramReports::route('/')];
    }
}
