<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Керівник відділу продажу має отримувати «Пропущені дзвінки» та «Нові заявки» (рішення власника 23.12.2026).
 * Лише додаємо посаду в одержувачі; чи увімкнений звіт, не змінюємо.
 */
return new class extends Migration
{
    public function up(): void
    {
        $positionId = DB::table('positions')->where('key', 'sales_head')->value('id');
        if (! $positionId) {
            return;
        }

        foreach ($this->reportIds() as $reportId) {
            DB::table('position_telegram_report')->insertOrIgnore(['telegram_report_id' => $reportId, 'position_id' => $positionId]);
        }
    }

    public function down(): void
    {
        $positionId = DB::table('positions')->where('key', 'sales_head')->value('id');

        DB::table('position_telegram_report')
            ->whereIn('telegram_report_id', $this->reportIds())
            ->where('position_id', $positionId)
            ->delete();
    }

    private function reportIds(): array
    {
        return DB::table('telegram_reports')->whereIn('type', ['manager_new_leads', 'missed_calls'])->pluck('id')->all();
    }
};
