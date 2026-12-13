<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Рішення власника 13.12.2026: роль «Керівник компанії» (Куц Сергій) має ПОВНИЙ доступ до модуля
 * «Постачальники» — не лише перегляд, а й створення, редагування в картці та видалення.
 * (Раніше роль мала лише View/ViewAny:Supplier.) Права видаються на рівні ролі, як і решта прав.
 * Ідемпотентна; відсутні права створюються, відсутні ролі пропускаються.
 */
return new class extends Migration
{
    private const ROLE = 'Керівник компанії';

    private const PERMISSIONS = ['Create:Supplier', 'Update:Supplier', 'Delete:Supplier', 'DeleteAny:Supplier'];

    public function up(): void
    {
        $roleId = DB::table('roles')->where('name', self::ROLE)->where('guard_name', 'web')->value('id');

        if (! $roleId) {
            return;
        }

        $now = now();

        foreach (self::PERMISSIONS as $permission) {
            $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);

            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Права ролей — це налаштування, а не схема: автоматично не забираємо.
    }
};
