<?php

namespace App\Livewire;

use App\Support\PanelBlocks;
use App\Support\RolePanels;
use Livewire\Component;

/**
 * Блоки-панелі (Панель менеджера, Панель керівника тощо) — окремий компонент, щоб його можна
 * було підключити на будь-якій сторінці: <livewire:panel-switcher />. Зараз стоїть на Дашборді
 * під основними показниками. Клік перемикає робоче місце (меню і панель) і відкриває Дашборд
 * тієї панелі. Рішення — docs/arch/positions.md.
 */
class PanelSwitcher extends Component
{
    public function choose(string $role)
    {
        $allowed = collect(PanelBlocks::forUser(auth()->user()))->pluck('role')->all();

        if (! in_array($role, $allowed, true)) {
            return null;
        }

        auth()->user()->update(['active_role' => $role]);

        // Домашня адреса панелі (/admin або /manager) веде на її Дашборд.
        return redirect(RolePanels::homeUrl(RolePanels::idForRole($role)));
    }

    public function render()
    {
        return view('livewire.panel-switcher', ['blocks' => PanelBlocks::forUser(auth()->user())]);
    }
}
