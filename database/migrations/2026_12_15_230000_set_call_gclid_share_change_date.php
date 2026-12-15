<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Виправлення requestIdleCallback на сайті (коміт 7cc39ad у balkony-vikna-laravel) запрацювало 15.12.2026 о 19:21 за Києвом.
 * «З дня змін» рахуємо з першого повного дня, 16.12.2026.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('telegram_reports')->where('type', 'call_gclid_share')->update([
            'options' => json_encode(['base_gclid' => 32, 'change_date' => '2026-12-16']),
            'updated_at' => now(),
        ]);
    }

    public function down(): void {}
};
