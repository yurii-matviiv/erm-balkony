<?php

namespace App\Support;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Блоки сторінки «Панелі»: які робочі місця (панелі) доступні користувачеві.
 * Список блоків — config/panels.php ('blocks'); рішення — docs/arch/positions.md.
 */
final class PanelBlocks
{
    /**
     * @return array<int, array{title:string, description:string, role:string, active:bool}>
     */
    public static function forUser(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $isSuper = $user->hasRole('super_admin');
        $userPositions = $user->positions->pluck('key')->all();
        $existingRoles = Role::query()->pluck('name')->all();
        $active = $user->getActiveRoleName();

        $blocks = [];

        if ($isSuper) {
            $blocks[] = [
                'title' => 'Повна панель',
                'description' => 'Супер-адміністратор: усі розділи системи',
                'role' => 'super_admin',
                'active' => $active === 'super_admin',
            ];
        }

        foreach (config('panels.blocks', []) as $block) {
            if (! array_intersect($block['positions'], $userPositions)) {
                continue;
            }

            // Меню береться з ролі, тож така роль має існувати; не супер-адмін ще й має її мати.
            if (! in_array($block['role'], $existingRoles, true)) {
                continue;
            }

            if (! $isSuper && ! $user->hasRole($block['role'])) {
                continue;
            }

            $blocks[] = [
                'title' => $block['title'],
                'description' => $block['description'],
                'role' => $block['role'],
                'active' => $active === $block['role'],
            ];
        }

        return $blocks;
    }
}
