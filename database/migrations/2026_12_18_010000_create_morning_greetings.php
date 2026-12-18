<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Ранкове привітання «Помічника БТВ» (рішення власника 18.12.2026): один фіксований текст для всіх, без AI, погоди й таблиць.
 * Створюється лише запис звіту, ВИМКНЕНИЙ: увімкнути на сторінці «Звіти в Telegram». docs/modules/morning-greeting.md
 * (Назва файлу історична, лишилась від першої версії з AI.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('telegram_reports')->where('type', 'morning_greeting')->exists()) {
            return;
        }

        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Ранкове привітання',
            'type' => 'morning_greeting',
            'enabled' => false,
            'times' => json_encode(['10:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['test_header' => false]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Усі, хто підключив бота: беремо всі посади (нова посада пізніше додається на сторінці звіту вручну).
        foreach (DB::table('positions')->pluck('id') as $positionId) {
            DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $positionId]);
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'morning_greeting')->delete();
    }
};
