<?php

namespace App\Filament\Resources\ConversionOutboxResource\Pages;

use App\Filament\Resources\ConversionOutboxResource;
use App\Models\ConversionOutbox;
use App\Services\Conversions\ConversionSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Artisan;

class ListConversionOutbox extends ListRecords
{
    protected static string $resource = ConversionOutboxResource::class;

    /**
     * Quick views: everything / what was sent today (Kyiv day) / what was re-sent with a found gclid.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $startOfToday = now('Europe/Kyiv')->startOfDay()->utc();

        $sentToday = fn (): int => ConversionOutbox::query()->where('sent_at', '>=', $startOfToday)->count();
        $resent = fn (): int => ConversionOutbox::query()->where('resend_reason', 'gclid_backfill')
            ->whereIn('status', [ConversionOutbox::STATUS_SENT, ConversionOutbox::STATUS_CONFIRMED])->count();

        return [
            'all' => Tab::make('Усі'),
            'sent_today' => Tab::make('Відправлені сьогодні')
                ->icon('heroicon-o-paper-airplane')
                ->badge($sentToday())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('sent_at', '>=', $startOfToday)->orderByDesc('sent_at')),
            'resent' => Tab::make('Дослані з gclid (надіслано)')
                ->icon('heroicon-o-arrow-path')
                ->badge($resent())
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('resend_reason', 'gclid_backfill')),
        ];
    }

    public function getSubheading(): ?string
    {
        $since = now()->subDays(30);
        $base = ConversionOutbox::query()->where('created_at', '>=', $since)
            ->whereIn('status', [ConversionOutbox::STATUS_SENT, ConversionOutbox::STATUS_CONFIRMED]);
        $total = (clone $base)->count();
        $withId = (clone $base)->whereNotNull('click_id')->where('click_id', '!=', '')->count();
        $waiting = ConversionOutbox::query()->where('status', ConversionOutbox::STATUS_PENDING)
            ->whereNotNull('gclid_deadline_at')->where('gclid_deadline_at', '>', now())->count();
        $pct = $total > 0 ? round($withId / $total * 100) : 0;

        return "За 30 днів надіслано {$total}, з gclid {$withId} ({$pct}%). Зараз чекають на gclid: {$waiting}.";
    }

    protected function getHeaderActions(): array
    {
        $modeLabels = ['off' => 'ВИМКНЕНО', 'validate' => 'ПЕРЕВІРКА (не надсилає)', 'live' => 'БОЙОВИЙ'];

        return [
            Action::make('settings')
                ->label(fn (): string => 'Режим: '.($modeLabels[ConversionSettings::mode()] ?? ConversionSettings::mode()))
                ->icon('heroicon-o-cog-6-tooth')
                ->color(fn (): string => match (ConversionSettings::mode()) {
                    'live' => 'danger',
                    'validate' => 'warning',
                    default => 'gray',
                })
                ->fillForm(fn (): array => [
                    'mode' => ConversionSettings::mode(),
                    'windows' => implode(', ', ConversionSettings::sendWindows()),
                    'buffer' => ConversionSettings::bufferMinutes(),
                    'binotel_check' => ConversionSettings::binotelCheck(),
                ])
                ->schema([
                    Select::make('mode')
                        ->label('Режим')
                        ->options([
                            'off' => 'Вимкнено: нічого не відбувається',
                            'validate' => 'Перевірка: збирається черга, Google лише перевіряє (нічого не надсилається)',
                            'live' => 'Бойовий: конверсії реально надсилаються в Google Ads',
                        ])
                        ->required()
                        ->helperText('Бойовий режим доступний після одноразового baseline (команда conversions:baseline).'),
                    TextInput::make('windows')
                        ->label('Вікна відправки (за Києвом), через кому')
                        ->placeholder('19:00, 21:00, 23:45')
                        ->helperText('Конверсія чекає найближчого вікна: за день заявка встигає заповнитися. Остання година закриває день: що з\'явилося після неї, іде у перше вікно наступного дня. Години мають збігатися з :00, :15, :30 або :45. Порожньо = без вікон, діє буфер нижче.'),
                    TextInput::make('buffer')
                        ->label('Буфер перед відправкою, хвилин (діє, лише якщо вікна порожні)')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1440)
                        ->required(),
                    Toggle::make('binotel_check')
                        ->label('Звіряти gclid з Binotel перед відправкою')
                        ->helperText('Немає gclid у заявці → шукаємо в інших заявках клієнта (для продажів) і в колтрекінгу Binotel. Кваліфіковані заявки-дзвінки без gclid чекають до останнього вікна дня (без вікон: до 23:00 за Києвом), потім відправляються з телефоном/email.'),
                ])
                ->modalHeading('Налаштування конверсій Google Ads')
                ->action(function (array $data): void {
                    if ($data['mode'] === 'live' && ConversionSettings::baselineAt() === null) {
                        Notification::make()->title('Спершу потрібен baseline')->body('Виконайте: php artisan conversions:baseline')->danger()->send();

                        return;
                    }

                    $rawWindows = trim((string) ($data['windows'] ?? ''));
                    $tokens = preg_split('/[\s,;]+/', $rawWindows, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $valid = ConversionSettings::parseWindows($rawWindows);

                    if (count($tokens) !== count($valid) || array_filter($valid, fn (string $t): bool => (int) substr($t, 3) % 15 !== 0) !== []) {
                        Notification::make()->title('Некоректні вікна відправки')->body('Формат: 19:00, 21:00, 23:45. Хвилини — 00, 15, 30 або 45, без повторів.')->danger()->send();

                        return;
                    }

                    ConversionSettings::setMode($data['mode']);
                    ConversionSettings::setSendWindows($rawWindows);
                    ConversionSettings::setBufferMinutes((int) $data['buffer']);
                    ConversionSettings::setBinotelCheck((bool) $data['binotel_check']);

                    Notification::make()->title('Збережено')->success()->send();
                }),

            Action::make('run_now')
                ->label('Запустити зараз')
                ->icon('heroicon-o-play')
                ->requiresConfirmation()
                ->modalDescription('Оновить чергу і відправить усе, що вже дочекалося свого вікна (або буфера, якщо вікна вимкнені), згідно з поточним режимом.')
                ->action(function (): void {
                    Artisan::call('conversions:run');

                    Notification::make()->title('Виконано')->body(trim(Artisan::output()) ?: 'Режим вимкнено — нічого не зроблено.')->success()->send();
                }),
        ];
    }
}
