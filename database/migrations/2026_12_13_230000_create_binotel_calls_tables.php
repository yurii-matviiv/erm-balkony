<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Сторінка «Не прийняті» (docs/modules/missed-calls.md). Наповнює команда calls:missed-sync (лише читання з Binotel).
 *  - binotel_calls: усі вхідні й вихідні дзвінки за останні ~62 дні (історія по номеру);
 *  - binotel_missed_numbers: по одному рядку на номер, по якому лишився пропущений без розмови (рахується з binotel_calls).
 * Час зберігається за Києвом «як на годиннику» (застосунок працює в UTC).
 * Право ViewAll:UnacceptedCalls: бачить дзвінки всіх менеджерів (з фільтром менеджерів); без нього — свої та спільні.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('binotel_missed_calls'); // першу версію таблиці (по дзвінку) не розгортали на хостингу

        Schema::create('binotel_calls', function (Blueprint $table) {
            $table->id();
            $table->string('binotel_call_id')->unique();
            $table->string('direction', 3); // in | out
            $table->dateTime('started_at');
            $table->string('phone', 32);
            $table->string('phone_key', 9);
            $table->string('disposition', 32);
            $table->unsignedInteger('wait_seconds')->default(0);
            $table->unsignedInteger('talk_seconds')->default(0);
            $table->string('employee_name')->nullable();
            $table->string('internal_number')->nullable(); // у Binotel тут іноді текст привітання, не лише номер
            $table->string('called_number', 64)->nullable();
            $table->string('called_name')->nullable();
            $table->string('binotel_name')->nullable();
            $table->timestamps();

            $table->index(['phone_key', 'started_at']);
            $table->index('started_at');
        });

        Schema::create('binotel_missed_numbers', function (Blueprint $table) {
            $table->id();
            $table->string('phone_key', 9)->unique();
            $table->string('phone', 32);
            $table->string('binotel_name')->nullable();
            $table->string('called_number', 64)->nullable();
            $table->string('called_name')->nullable();
            $table->dateTime('last_missed_at')->index();
            $table->unsignedInteger('missed_count')->default(1);
            $table->unsignedInteger('callbacks_count')->default(0);
            $table->dateTime('last_event_at');
            $table->string('last_event_direction', 3);
            $table->string('last_event_disposition', 32);
            $table->unsignedInteger('last_event_talk_seconds')->default(0);
            $table->unsignedBigInteger('client_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('manager_id')->nullable()->index();
            $table->timestamps();
        });

        $now = now();
        $permission = 'ViewAll:UnacceptedCalls';
        $permissionId = DB::table('permissions')->where('name', $permission)->where('guard_name', 'web')->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => $permission, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['super_admin', 'Адмін', 'Керівник відділу продажу', 'Керівник компанії'] as $role) {
            $roleId = DB::table('roles')->where('name', $role)->where('guard_name', 'web')->value('id');
            if ($roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('binotel_missed_numbers');
        Schema::dropIfExists('binotel_calls');
        DB::table('permissions')->where('name', 'ViewAll:UnacceptedCalls')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
