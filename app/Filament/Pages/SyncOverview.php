<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу на нову базу (див. docs/LEGACY-CLEANUP.md).

namespace App\Filament\Pages;

use App\Models\AppSetting;
use App\Services\Sync\SyncMapperRegistry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * "Синхронізація зі старої БД" — the entry point of the data migration tool.
 *
 * Header controls:
 *   • Toggle авто-синхронізації — вмикає/вимикає планувальник sync:legacy --scheduled
 *     (кожні 5 хв). Зберігається в app_settings. Червоний стан = тумблер увімкнено,
 *     але планувальник не викликає команду (heartbeat sync_scheduler_tick_at старший за 15 хв).
 *   • "Синхронізувати все зараз" — запускає всі мапери in-process,
 *     аналог ручного `php artisan sync:legacy`.
 *
 * Table: one row per registered SyncMapper with old/new counts and status.
 * Clicking a row opens SyncTableDetail for side-by-side inspection.
 */
class SyncOverview extends Page implements HasTable
{
    use \App\Filament\Concerns\RequiresViewPermission;

    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    protected static string|\UnitEnum|null $navigationGroup = 'Синхронізація';

    protected static ?string $navigationLabel = 'Синхронізація зі старої БД';

    protected static ?string $title = 'Синхронізація зі старої БД';

    protected static ?string $slug = 'sync';

    protected string $view = 'filament.pages.sync-overview';

    // ──────────────────────────────────────────────
    // Header actions
    // ──────────────────────────────────────────────

    /**
     * Чи планувальник реально викликає sync:legacy --scheduled (heartbeat пише сама команда).
     * Планувальник тікає кожні 5 хв; поріг 15 хв дає запас на один пропуск.
     */
    protected function schedulerAlive(): bool
    {
        $tick = AppSetting::get('sync_scheduler_tick_at');

        return $tick !== null && \Carbon\Carbon::parse($tick)->diffInMinutes(now()) <= 15;
    }

    /** Звідки читаємо дані: з'єднання `legacy` (лише читання), без пароля. */
    public function getSubheading(): ?string
    {
        $c = config('database.connections.legacy');

        return "Джерело: {$c['username']}@{$c['host']} / {$c['database']} (лише читання).";
    }

    private function syncAction(string $name, bool $quick): Action
    {
        return Action::make($name)
                ->label($quick ? 'Синхронізувати останні зміни' : 'Синхронізувати все зараз')
                ->icon('heroicon-o-arrow-path')
                ->color($quick ? 'success' : 'primary')
                ->requiresConfirmation()
                ->modalHeading($quick ? 'Синхронізувати останні зміни?' : 'Запустити повну синхронізацію?')
                ->modalDescription($quick ? 'Лише останні записи кожної таблиці. Швидко.' : 'Всі таблиці будуть синхронізовані зі старої БД. Це може зайняти кілька хвилин.')
                ->modalSubmitActionLabel('Запустити')
                ->action(function () use ($quick) {
                    // Локально .env навмисно вказує на стару копію БД, а жива база
                    // підключається лише скриптом run-sync.ps1 (пароль з ro.pwd).
                    // Тому на ПК кнопка запускає саме цей скрипт — ту саму справжню
                    // синхронізацію, що й задача Windows.
                    $script = base_path('scripts/local-sync/run-sync.ps1');
                    if (PHP_OS_FAMILY === 'Windows'
                        && config('database.connections.legacy.host') === '127.0.0.1'
                        && is_file($script)) {
                        $process = new \Symfony\Component\Process\Process(
                            ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script, ...($quick ? ['-Force', '-Quick'] : ['-Force'])],
                            base_path()
                        );
                        $process->setTimeout(1800);
                        // PowerShell 5 падає з помилкою 8009001d, якщо з PHP-процесу
                        // йому не передати системні змінні середовища Windows.
                        $env = [];
                        foreach (array_merge($_SERVER, $_ENV, getenv() ?: []) as $k => $v) {
                            if (is_string($v) && is_string($k)) {
                                $env[$k] = $v;
                            }
                        }
                        $env['SystemRoot'] = $env['SystemRoot'] ?? ($env['SYSTEMROOT'] ?? 'C:\\Windows');
                        $env['windir']     = $env['windir'] ?? $env['SystemRoot'];
                        $process->setEnv($env);
                        $process->run();
                        $out = $process->getOutput() . $process->getErrorOutput();
                        // Вивід PowerShell може бути в UTF-16 — приводимо до UTF-8.
                        if (str_contains($out, "\0")) {
                            $out = mb_convert_encoding($out, 'UTF-8', 'UTF-16LE');
                        }
                        $out = trim($out);

                        Notification::make()
                            ->title($process->isSuccessful() && str_contains($out, 'Done.')
                                ? 'Синхронізацію з живої БД завершено'
                                : 'Синхронізація з живої БД не вдалась')
                            ->body(mb_substr($out, -600))
                            ->color($process->isSuccessful() && str_contains($out, 'Done.') ? 'success' : 'danger')
                            ->send();

                        return;
                    }

                    $totalCreated = 0;
                    $totalUpdated = 0;
                    $totalSkipped = 0;
                    $failed       = 0;

                    foreach (SyncMapperRegistry::all() as $mapper) {
                        try {
                            $result        = $mapper->run($quick);
                            $totalCreated += $result['created'];
                            $totalUpdated += $result['updated'];
                            $totalSkipped += $result['skipped'];
                        } catch (\Throwable) {
                            $failed++;
                        }
                    }

                    AppSetting::set('sync_last_run_at', now()->toIso8601String());
                    if (! $quick) {
                        AppSetting::set('sync_last_full_at', now()->toIso8601String());
                    }

                    Notification::make()
                        ->title('Синхронізацію завершено')
                        ->body(implode(' · ', array_filter([
                            "Додано: {$totalCreated}",
                            "Оновлено: {$totalUpdated}",
                            $totalSkipped ? "Пропущено: {$totalSkipped}" : null,
                            $failed ? "Помилок: {$failed}" : null,
                        ])))
                        ->color($failed ? 'warning' : 'success')
                        ->send();
                });
    }

    protected function getHeaderActions(): array
    {
        $lastRun     = AppSetting::get('sync_last_run_at');
        $lastRunText = $lastRun
            ? 'Останній синк: ' . \Carbon\Carbon::parse($lastRun)->diffForHumans()
            : 'Ще не запускався';

        return [
            // ── Toggle авто-синхронізації ──────────────────
            // Every text below is a Closure reading the CURRENT setting.
            // The previous version captured the state once per render and
            // hardcoded the modal for the "disable" direction only — so
            // with auto-sync OFF the dialog still said "Вимкнути?" and
            // enabling looked impossible (found by the user on hosting).
            Action::make('toggle_auto_sync')
                ->label(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? ($this->schedulerAlive() ? 'Авто-синк: УВІМКНЕНО' : 'Авто-синк: УВІМКНЕНО, але планувальник НЕ ПРАЦЮЄ')
                    : 'Авто-синк: ВИМКНЕНО')
                ->icon(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? 'heroicon-o-pause-circle'
                    : 'heroicon-o-play-circle')
                ->color(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? ($this->schedulerAlive() ? 'success' : 'danger')
                    : 'gray')
                ->badge($lastRunText)
                ->badgeColor('gray')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? 'Вимкнути авто-синхронізацію?'
                    : 'Увімкнути авто-синхронізацію?')
                ->modalDescription(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? 'Планувальник більше не буде синхронізувати дані зі старої БД. Вручну можна запустити в будь-який момент.'
                    : 'Планувальник запускатиме sync:legacy --scheduled кожні 5 хв, а сама синхронізація відбуватиметься не частіше за вказаний інтервал. Потрібен працюючий планувальник: cron на хостингу, локально завдання Windows (див. docs/arch/sync-legacy.md).')
                ->modalSubmitActionLabel(fn (): string => AppSetting::getBool('sync_auto_enabled', false)
                    ? 'Вимкнути'
                    : 'Увімкнути')
                ->action(function (): void {
                    $new = ! AppSetting::getBool('sync_auto_enabled', false);
                    AppSetting::set('sync_auto_enabled', $new ? '1' : '0');

                    Notification::make()
                        ->title($new
                            ? 'Авто-синхронізацію увімкнено'
                            : 'Авто-синхронізацію вимкнено')
                        ->body($new
                            ? 'sync:legacy --scheduled запускатиметься кожні 5 хв (з урахуванням інтервалу).'
                            : 'Планувальник більше не буде запускати синхронізацію.')
                        ->color($new ? 'success' : 'warning')
                        ->send();
                }),

            // ── Інтервал авто-синхронізації ────────────────
            // Stored in app_settings (sync_interval_minutes); the
            // scheduler ticks every 5 minutes, but sync:legacy
            // --scheduled exits early until this many minutes passed
            // since the last completed run — see SyncFromLegacy. Lets
            // the admin run hourly during quiet development and drop
            // back to every minute when managers go live, without
            // touching crontab or redeploying.
            Action::make('sync_interval')
                ->label(fn (): string => 'Інтервал: '
                    .max(1, (int) AppSetting::get('sync_interval_minutes', '1')).' хв')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->modalHeading('Інтервал авто-синхронізації')
                ->modalDescription('Як часто виконується синхронізація зі старої БД. Планувальник перевіряє кожні 5 хв, тому реальний мінімум — 5 хв (значення 1–5 працюють як 5). 60 — раз на годину (тихий режим розробки).')
                ->modalSubmitActionLabel('Зберегти')
                ->form([
                    \Filament\Forms\Components\TextInput::make('interval')
                        ->label('Хвилин між синхронізаціями')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(1440)
                        ->required()
                        ->default(fn (): int => max(1, (int) AppSetting::get('sync_interval_minutes', '1'))),
                ])
                ->action(function (array $data): void {
                    $interval = max(1, min(1440, (int) $data['interval']));
                    AppSetting::set('sync_interval_minutes', (string) $interval);

                    Notification::make()
                        ->title('Інтервал збережено')
                        ->body("Авто-синхронізація виконуватиметься не частіше, ніж раз на {$interval} хв.")
                        ->color('success')
                        ->send();
                }),

            // ── Синхронізувати все зараз ───────────────────
            $this->syncAction('sync_quick_now', true),
            $this->syncAction('sync_all_now', false),
        ];
    }

    // ──────────────────────────────────────────────
    // Table
    // ──────────────────────────────────────────────

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): array {
                $rows = [];

                foreach (SyncMapperRegistry::all() as $mapper) {
                    $oldCount    = $mapper->oldCount();
                    $syncedCount = $mapper->syncedCount();

                    $rows[$mapper->key()] = [
                        'key'          => $mapper->key(),
                        'label'        => $mapper->label(),
                        'old_table'    => $mapper->oldTable(),
                        'new_table'    => $mapper->newTable(),
                        'old_count'    => $oldCount,
                        'synced_count' => $syncedCount,
                        'status'       => match (true) {
                            $oldCount > 0 && $syncedCount >= $oldCount => 'done',
                            $syncedCount > 0                           => 'partial',
                            default                                    => 'none',
                        },
                    ];
                }

                return $rows;
            })
            ->columns([
                TextColumn::make('label')
                    ->label('Таблиця')
                    ->description(fn (array $record): string => "{$record['old_table']} → {$record['new_table']}")
                    ->weight('bold'),

                TextColumn::make('old_count')
                    ->label('Записів у старій БД')
                    ->numeric(),

                TextColumn::make('synced_count')
                    ->label('Синхронізовано в новій')
                    ->numeric(),

                IconColumn::make('status')
                    ->label('Статус')
                    ->icon(fn (string $state): string => match ($state) {
                        'done'    => 'heroicon-o-check-circle',
                        'partial' => 'heroicon-o-exclamation-circle',
                        default   => 'heroicon-o-minus-circle',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'done'    => 'success',
                        'partial' => 'warning',
                        default   => 'gray',
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Переглянути')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->url(fn (array $record): string => SyncTableDetail::getUrl(['mapper' => $record['key']])),
            ]);
    }
}
