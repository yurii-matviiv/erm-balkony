<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

/**
 * Графік монтажів — full-page calendar showing orders with montage_date.
 *
 * Uses FullCalendar.js v6 (CDN) rendered in a Blade view. Events are
 * fetched from /admin/api/montage-events (see routes/web.php) as JSON,
 * so the calendar can lazy-load data per visible month without loading
 * all 2000+ orders upfront.
 *
 * Two display modes (toggled client-side, remembered in localStorage):
 *   - "По адресі"       (default) — each chip shows the order address
 *   - "По монтажниках"            — each chip shows the installer name
 *
 * Chip colors are deterministic per installer_id (same palette in PHP +
 * JS), so the same person always gets the same color across page loads.
 *
 * Усі ролі бачать повний графік монтажів, як у старій CRM (рішення 13.12.2026).
 */
class MontageCalendar extends Page
{
    use \App\Filament\Concerns\RequiresViewPermission;

    protected string $view = 'filament.pages.montage-calendar';

    protected static ?string $navigationLabel = 'Графік монтажів';
    protected static ?string $title           = 'Графік монтажів';
    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-calendar-days';
    protected static \UnitEnum|string|null $navigationGroup = 'Замовлення';
    protected static ?int    $navigationSort  = 10;

    /**
     * Активні монтажники для фільтра-списку з галочками (ті, хто хоч раз був монтажником
     * у замовленні, як і в картці монтажника). Неактивні сюди не потрапляють.
     *
     * @return array<int, array{id:int,name:string}>
     */
    public function getInstallerOptions(): array
    {
        return \App\Models\User::query()
            ->where('is_active', true)
            ->whereHas('installerOrders')
            ->get(['id', 'name'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim((string) $u->name)])
            ->sortBy(fn ($u) => mb_strtolower($u['name']))
            ->values()
            ->all();
    }
}
