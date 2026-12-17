<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Підказки менеджеру по його заявках (АІ-помічник з заявками, рівень 1 без ШІ). Створюється вимкненим:
 * увімкнути на сторінці «Звіти в Telegram», коли менеджери підключать бот. docs/modules/ai-assistant.md
 * test_header = true: ТИМЧАСОВИЙ рядок «для менеджера …» зверху на час тестування; перед бойовим запуском вимкнути.
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Менеджеру: підказки по заявках (АІ-помічник)',
            'type' => 'manager_hints',
            'enabled' => false,
            'times' => json_encode(['10:00', '14:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['days' => 10, 'max_hints' => 1, 'test_header' => true]),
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
        DB::table('telegram_reports')->where('type', 'manager_hints')->delete();
    }
};
