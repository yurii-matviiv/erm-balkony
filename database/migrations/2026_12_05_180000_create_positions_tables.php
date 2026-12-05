<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Посади співробітників (docs/arch/positions.md).
 *
 * - `positions` — довідник посад.
 * - `position_user` — зв'язок «користувач ↔ посади»: у людини може бути кілька посад або жодної.
 *
 * Посада НЕ залежить від ролі. Ці таблиці немає в старій CRM, тому sync:legacy їх не чіпає
 * (UsersSyncMapper оновлює лише власний список колонок users і ролі Spatie).
 *
 * Початкове призначення посад за роллю робиться ОДИН РАЗ тут, у міграції, а не в синхронізації:
 * інакше кожен її запуск скасовував би ручні зміни посад.
 */
return new class extends Migration
{
    /** key => [назва, порядок] */
    private const POSITIONS = [
        'sales_manager' => ['Менеджер з продажу', 10],
        'surveyor' => ['Замірник', 20],
        'senior_manager' => ['Старший менеджер', 30],
        'sales_head' => ['Керівник відділу продажів', 40],
        'company_head' => ['Керівник компанії', 50],
        'accountant' => ['Бухгалтер', 60],
        'analyst' => ['Аналітик', 70],
        'administrator' => ['Адміністратор', 80],
        'hiring_head' => ['Керівник відділу найму', 90],
    ];

    /** Роль (Spatie) => посади, що видаються одноразово. super_admin окремо — отримує всі. */
    private const ROLE_TO_POSITIONS = [
        'Менеджер' => ['sales_manager', 'surveyor'],
        'Керівник відділу продажу' => ['sales_head'],
        'Керівник компанії' => ['company_head'],
        'Адмін' => ['administrator'],
        'Фінансист' => ['accountant'],
    ];

    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 50)->unique();
            $table->string('name', 100);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('position_user', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['user_id', 'position_id']);
        });

        $now = now();
        foreach (self::POSITIONS as $key => [$name, $sort]) {
            DB::table('positions')->insert(['key' => $key, 'name' => $name, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        }

        $positionIds = DB::table('positions')->pluck('id', 'key');

        // Посади за роллю — одноразово.
        foreach (self::ROLE_TO_POSITIONS as $roleName => $keys) {
            $userIds = $this->userIdsWithRole($roleName);
            foreach ($keys as $key) {
                $this->attach($userIds, (int) $positionIds[$key], $now);
            }
        }

        // super_admin — усі посади (щоб перемикатися між панелями).
        $superIds = $this->userIdsWithRole('super_admin');
        foreach ($positionIds as $positionId) {
            $this->attach($superIds, (int) $positionId, $now);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('position_user');
        Schema::dropIfExists('positions');
    }

    /** @return array<int, int> */
    private function userIdsWithRole(string $roleName): array
    {
        $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');

        if ($roleId === null) {
            return [];
        }

        return DB::table('model_has_roles')
            ->where('role_id', $roleId)
            ->where('model_type', \App\Models\User::class)
            ->pluck('model_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** @param array<int, int> $userIds */
    private function attach(array $userIds, int $positionId, $now): void
    {
        foreach ($userIds as $userId) {
            DB::table('position_user')->insertOrIgnore([
                'user_id' => $userId,
                'position_id' => $positionId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
