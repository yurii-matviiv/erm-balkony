<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Нагадування менеджерам вказати, чи є програма «єВідновлення» (АІ-помічник з заявками, рішення власника 17.12.2026).
 * Список заявок о 12:00 і 16:00 за Києвом, лише в робочий час. Одержувачі ті самі, що й у підказок по заявках.
 * docs/modules/ai-assistant.md
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('telegram_reports')->where('type', 'restoration_status')->exists()) {
            return;
        }

        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Менеджеру: статус програми «єВідновлення» (АІ-помічник)',
            'type' => 'restoration_status',
            'enabled' => true,
            'times' => json_encode(['12:00', '16:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['days' => 10, 'workdays_only' => true, 'test_header' => false]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $positionIds = DB::table('positions')->whereIn('key', ['sales_manager', 'sales_head', 'company_head'])->pluck('id');
        foreach ($positionIds as $positionId) {
            DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $positionId]);
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'restoration_status')->delete();
    }
};
