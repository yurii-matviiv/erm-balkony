<?php

namespace App\Filament\Pages;

use App\Models\TelegramConfirmation;
use App\Models\User;
use App\Services\Telegram\TelegramConfirmations;
use BackedEnum;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Підтвердження менеджерів»: менеджер підтверджує дію кнопкою в Telegram, ERM зберігає хто й коли (docs/modules/telegram.md).
 *
 * ТЕСТОВА версія: доступна лише super_admin і працює тільки з його власним Telegram (прив'язка, тестове повідомлення,
 * тестове повідомлення з кнопкою, перевірка відповіді). Менеджерам нічого не надсилається.
 */
class ManagerConfirmations extends Page implements HasTable
{
    use InteractsWithTable;

    /** Ролі, чиї користувачі підключаються до бота (рішення користувача 05.12.2026). Беруться лише активні. */
    public const ROLES = TelegramConfirmations::ROLES;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paper-airplane';

    protected static ?string $navigationLabel = 'Підтвердження менеджерів';

    protected static ?string $title = 'Підтвердження менеджерів';

    protected static ?string $slug = 'manager-confirmations';

    protected static string|\UnitEnum|null $navigationGroup = 'Заявки';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.pages.manager-confirmations';

    protected Width|string|null $maxContentWidth = Width::Full;

    /** Лише super_admin (тестовий режим). Інші ролі не бачать сторінку, навіть за прямим посиланням. */
    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('super_admin') ?? false;
    }

    public function service(): TelegramConfirmations
    {
        return app(TelegramConfirmations::class);
    }

    public function linkUrl(): ?string
    {
        return $this->service()->linkUrl(auth()->user());
    }

    public function isLinked(): bool
    {
        return filled(auth()->user()?->telegram_chat_id);
    }

    private function listQuery(): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn (Builder $q) => $q->whereIn('name', self::ROLES));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->listQuery()
                ->with('roles')
                ->withCount([
                    'telegramConfirmations as sent_count' => fn (Builder $q) => $q->whereNotNull('sent_at'),
                    'telegramConfirmations as confirmed_count' => fn (Builder $q) => $q->whereNotNull('confirmed_at'),
                    // Активність з ботом за 10 днів (усі повідомлення й натискання разом, telegram_bot_events).
                    'telegramBotEvents as messages_10d' => fn (Builder $q) => $q->where('kind', 'message')->where('created_at', '>=', now()->subDays(10)),
                    'telegramBotEvents as clicks_10d' => fn (Builder $q) => $q->where('kind', 'click')->where('created_at', '>=', now()->subDays(10)),
                ])
                ->withMax(['telegramBotEvents as last_click_at' => fn (Builder $q) => $q->where('kind', 'click')], 'created_at'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->reorder()->orderBy('id'))
            ->paginated(false)
            ->striped()
            ->columns([
                TextColumn::make('name')
                    ->label('Користувач')
                    ->getStateUsing(fn (User $record): string => trim(preg_replace('/\s+/', ' ', $record->name.' '.$record->last_name))),

                TextColumn::make('roles_list')
                    ->label('Роль')
                    ->badge()
                    ->getStateUsing(fn (User $record): array => $record->roles->pluck('name')->intersect(self::ROLES)->values()->all()),

                IconColumn::make('telegram_chat_id')
                    ->label('Telegram')
                    ->boolean()
                    ->getStateUsing(fn (User $record): bool => filled($record->telegram_chat_id))
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-clock')
                    ->trueColor('success')
                    ->falseColor('gray')
                    ->tooltip(fn (User $record): string => filled($record->telegram_chat_id) ? 'Бот активний' : 'Ще не підключено'),

                TextColumn::make('telegram_linked_at')
                    ->label('Підключено')
                    ->formatStateUsing(fn ($state): string => $state->timezone('Europe/Kyiv')->format('d.m.Y H:i'))
                    ->placeholder('—'),

                // Головний індикатор: коли востаннє натискав щось у повідомленнях бота.
                TextColumn::make('last_click_at')
                    ->label('Остання активність')
                    ->formatStateUsing(fn ($state): string => Carbon::parse($state)->timezone('Europe/Kyiv')->format('d.m.Y H:i'))
                    ->description(fn ($state): ?string => $state ? Carbon::parse($state)->diffForHumans() : null)
                    ->placeholder('ще не натискав'),

                TextColumn::make('activity_10d')
                    ->label('За 10 днів: повідомлень / натискань')
                    ->getStateUsing(fn (User $record): string => ($record->messages_10d ?? 0).' / '.($record->clicks_10d ?? 0))
                    ->badge()
                    ->color(fn (User $record): string => ($record->messages_10d ?? 0) === 0 ? 'gray' : (($record->clicks_10d ?? 0) === 0 ? 'danger' : 'success'))
                    ->tooltip('Скільки повідомлень бот надіслав працівнику і скільки разів він натиснув кнопку чи посилання. Червоне: повідомлення були, натискань немає.'),

                TextColumn::make('sent_count')->label('Надіслано'),
                TextColumn::make('confirmed_count')->label('Підтверджено'),
            ])
            ->recordActions([
                // Тест: повідомлення з кнопкою «ОК» саме цьому користувачу. Неактивна, поки людина не підключила Telegram.
                Action::make('test')
                    ->label('Тест')
                    ->icon('heroicon-o-paper-airplane')
                    ->disabled(fn (User $record): bool => blank($record->telegram_chat_id))
                    ->tooltip(fn (User $record): ?string => blank($record->telegram_chat_id) ? 'Спочатку користувач має підключити Telegram' : null)
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => 'Надіслати тест: '.trim($record->name.' '.$record->last_name))
                    ->modalDescription('Користувач отримає повідомлення в Telegram з кнопкою «ОК». Коли він її натисне, у таблиці з\'явиться підтвердження.')
                    ->modalSubmitActionLabel('Надіслати')
                    ->action(function (User $record): void {
                        $row = $this->service()->sendConfirmation(
                            $record,
                            "🧪 <b>Тест ERM</b>\nНатисни <b>ОК</b>, щоб підтвердити, що тест спрацював.",
                            'ОК',
                        );

                        Notification::make()
                            ->title($row ? 'Тест надіслано' : 'Не вдалося надіслати (див. лог)')
                            ->{$row ? 'success' : 'danger'}()
                            ->send();
                    }),

                Action::make('link')
                    ->label('Посилання')
                    ->icon('heroicon-o-link')
                    ->color('gray')
                    ->modalHeading(fn (User $record): string => 'Посилання для підключення: '.trim($record->name.' '.$record->last_name))
                    ->modalContent(fn (User $record) => view('filament.pages.manager-confirmations-link', ['url' => $this->service()->linkUrl($record)]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Закрити'),

                // Скинути прив'язку Telegram, щоб людина могла пройти Start ще раз (для тестів). Журнал підтверджень не чіпає.
                Action::make('unlinkUser')
                    ->label('Відключити')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (User $record): bool => filled($record->telegram_chat_id))
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => 'Відключити Telegram: '.trim($record->name.' '.$record->last_name))
                    ->modalDescription('Прив\'язку буде скинуто. Щоб підключитись знову, людина має ще раз натиснути «Підключитись» і Start.')
                    ->modalSubmitActionLabel('Відключити')
                    ->action(function (User $record): void {
                        $record->forceFill(['telegram_chat_id' => null, 'telegram_linked_at' => null])->save();
                        Notification::make()->title('Telegram відключено')->success()->send();
                    }),
            ]);
    }

    /** Чи треба питати Telegram про нові відповіді: хтось зі списку ще не підключений, або є тест із кнопкою, що чекає натискання (до 30 хв). */
    public function needsPolling(): bool
    {
        if ($this->listQuery()->whereNull('telegram_chat_id')->exists()) {
            return true;
        }

        return TelegramConfirmation::query()
            ->whereNotNull('sent_at')
            ->whereNull('confirmed_at')
            ->where('sent_at', '>', now()->subMinutes(30))
            ->exists();
    }

    /** Перевірка при відкритті сторінки і далі кожні кілька секунд, але лише поки є що чекати (Start або натискання кнопки). */
    public function mount(): void
    {
        $this->refreshStatus();
    }

    public function refreshStatus(): void
    {
        if (! $this->needsPolling() || ! $this->service()->enabled()) {
            return;
        }

        $stats = $this->service()->pollUpdates();
        auth()->user()->refresh();

        if ($stats['linked']) {
            Notification::make()->title('Telegram підключено')->success()->send();
        }
        if ($stats['confirmed']) {
            Notification::make()->title('Підтвердження отримано')->success()->send();
        }
    }

    public function unlink(): void
    {
        auth()->user()->forceFill(['telegram_chat_id' => null, 'telegram_linked_at' => null])->save();
        Notification::make()->title('Telegram відключено')->success()->send();
    }
}
