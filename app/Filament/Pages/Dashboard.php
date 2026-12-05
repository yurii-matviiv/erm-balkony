<?php

namespace App\Filament\Pages;

use App\Services\Navigation\NavigationResolver;

/**
 * Replaces Filament's stock Dashboard: instead of greeting everyone with
 * the generic "Інфопанель", each user lands on the FIRST page of their
 * own (role-configured) sidebar — per explicit request. The per-role
 * sidebar already encodes "what matters most" for every role (see
 * NavigationResolver), so the first item is the natural home page.
 *
 * Behaviour details:
 * - If the first sidebar item IS this dashboard, the user (or the admin
 *   configuring that role's sidebar) put it there deliberately — no
 *   redirect, the dashboard renders as usual.
 * - If the sidebar is empty (role with nothing enabled yet), there is
 *   nowhere to go — dashboard renders as a safe fallback.
 */
class Dashboard extends \Filament\Pages\Dashboard
{
    /**
     * Ролі, для яких головна сторінка — дашборд із 5 картками найчастіших сторінок
     * (за активною роллю, як і вибір панелі). Решту, як і раніше, переспрямовує на
     * перший пункт їхнього меню.
     */
    public const CARD_ROLES = ['super_admin', 'Адмін', 'Керівник компанії'];

    protected string $view = 'filament.pages.dashboard';

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Дашборд';
    }

    public function getWidgets(): array
    {
        return [];
    }

    /** @return list<array<string, mixed>> */
    public function getCards(): array
    {
        $user = auth()->user();

        return $user ? \App\Services\Dashboard\PopularPages::forUser($user) : [];
    }

    public function mount(): void
    {
        $user = auth()->user();

        if (! $user) {
            return;
        }

        if (in_array($user->getActiveRoleName(), self::CARD_ROLES, true)) {
            return;
        }

        // Хто має вибір між панелями, завжди бачить Дашборд (там блоки «Панелі»),
        // а не перекидається на перший пункт меню. Решта — як і раніше.
        if (count(\App\Support\PanelBlocks::forUser($user)) > 1) {
            return;
        }

        $first = NavigationResolver::resolveForSidebar($user->getActiveRoleName())
            ->flatMap(fn (array $group) => $group['items'])
            // "Додати заявку" is an ACTION shortcut (opens a create modal),
            // not a place to land: as the first item it made every login open
            // the "Нова заявка" form. Skip it when picking the home page.
            ->reject(fn (array $item): bool => ($item['key'] ?? null) === 'quick-create-lead')
            ->first();

        if ($first && filled($first['url'] ?? null) && $first['url'] !== static::getUrl()) {
            $this->redirect($first['url']);
        }
    }
}
