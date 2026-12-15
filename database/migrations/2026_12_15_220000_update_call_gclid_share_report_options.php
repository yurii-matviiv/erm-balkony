<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Звіт «фіксація рекламних дзвінків»: остаточний формат власника 15.12.2026. База 32% (15.11–14.12), «З дня змін»
 * рахується від options.change_date (ставиться в «Звіти в Telegram», коли виправлення на сайті запрацює).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('telegram_reports')->where('type', 'call_gclid_share')->update([
            'name' => 'Звіт: фіксація рекламних дзвінків',
            'options' => json_encode(['base_gclid' => 32, 'change_date' => null]),
            'updated_at' => now(),
        ]);
    }

    public function down(): void {}
};
