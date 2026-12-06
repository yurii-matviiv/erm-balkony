<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Незакриті пропущені дзвінки через АІ-помічника (кожному менеджеру свої + спільні без менеджера).
 * Створюється вимкненим: старе сповіщення calls:missed-notify у чат заявок поки працює. docs/modules/telegram-reports.md
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Пропущені дзвінки: свої і спільні',
            'type' => 'missed_calls',
            'enabled' => false,
            'times' => json_encode(['09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['workdays_only' => true]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $position = DB::table('positions')->where('key', 'sales_manager')->value('id');
        if ($position) {
            DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $position]);
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'missed_calls')->delete();
    }
};
