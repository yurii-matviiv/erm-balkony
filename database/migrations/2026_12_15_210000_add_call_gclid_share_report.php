<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Щоденний звіт власнику о 21:10 (Осло): частка дзвінків з рекламним ідентифікатором (gclid), рішення власника 15.12.2026.
 * Одержувачі як у звітах конверсій: посада company_head. docs/modules/telegram-reports.md
 */
return new class extends Migration
{
    public function up(): void
    {
        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Дзвінки з рекламним ідентифікатором (gclid)',
            'type' => 'call_gclid_share',
            'enabled' => true,
            'times' => json_encode(['21:10']),
            'timezone' => 'Europe/Oslo',
            'options' => json_encode(['base_gclid' => 32, 'base_sent' => 29]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $position = DB::table('positions')->where('key', 'company_head')->value('id');
        if ($position) {
            DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $position]);
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'call_gclid_share')->delete();
    }
};
