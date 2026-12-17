<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Підказки менеджерам (АІ-помічник з заявками): вмикаємо розсилку (рішення власника 17.12.2026).
 * Одержувачі: «Менеджер з продажу» (свої заявки) і керівники («Керівник відділу продажів», «Керівник компанії»:
 * заявки всіх менеджерів). Час 10:00, 12:00 і 15:00 за Києвом, лише в робочий час компанії (options.workdays_only).
 * Тестовий рядок «для менеджера» вимкнено. Змінити можна на сторінці «Звіти в Telegram».
 * docs/modules/ai-assistant.md
 */
return new class extends Migration
{
    public function up(): void
    {
        $report = DB::table('telegram_reports')->where('type', 'manager_hints')->first();
        if (! $report) {
            return;
        }

        DB::table('telegram_reports')->where('id', $report->id)->update([
            'enabled' => true,
            'times' => json_encode(['10:00', '12:00', '15:00']),
            'options' => json_encode(['days' => 10, 'max_hints' => 1, 'workdays_only' => true, 'test_header' => false]),
            'updated_at' => now(),
        ]);

        $positionIds = DB::table('positions')->whereIn('key', ['sales_manager', 'sales_head', 'company_head'])->pluck('id');
        foreach ($positionIds as $positionId) {
            $exists = DB::table('position_telegram_report')
                ->where('telegram_report_id', $report->id)->where('position_id', $positionId)->exists();
            if (! $exists) {
                DB::table('position_telegram_report')->insert(['telegram_report_id' => $report->id, 'position_id' => $positionId]);
            }
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'manager_hints')->update(['enabled' => false, 'updated_at' => now()]);
    }
};
