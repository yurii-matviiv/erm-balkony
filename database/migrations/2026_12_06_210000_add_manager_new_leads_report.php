<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Звіт менеджерам: їхні заявки в «Новий» (АІ-помічник). Створюється вимкненим: увімкнути й задати час
 * на сторінці «Звіти в Telegram», коли менеджери підключать бот. docs/modules/telegram-reports.md
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Менеджеру: заявки в статусі «Новий»',
            'type' => 'manager_new_leads',
            'enabled' => false,
            'times' => json_encode(['09:00', '15:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['days' => 10]),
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
        DB::table('telegram_reports')->where('type', 'manager_new_leads')->delete();
    }
};
