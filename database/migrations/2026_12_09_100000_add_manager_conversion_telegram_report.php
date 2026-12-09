<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Рядок звіту «Конверсія менеджерів» для бота (лише за запитом з /menu, за розкладом не шлеться: вимкнений, без одержувачів).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('telegram_reports')->where('type', 'manager_conversion')->exists()) {
            return;
        }

        DB::table('telegram_reports')->insert([
            'name' => 'Конверсія менеджерів (за запитом)',
            'type' => 'manager_conversion',
            'enabled' => false,
            'times' => json_encode([]),
            'timezone' => 'Europe/Kyiv',
            'options' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'manager_conversion')->delete();
    }
};
