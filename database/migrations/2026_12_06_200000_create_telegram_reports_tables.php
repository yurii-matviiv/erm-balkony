<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Звіти в Telegram: який звіт, кому (посади і/або люди), коли (час, часовий пояс) і журнал відправок.
 * Сторінка «Налаштування → Звіти в Telegram». docs/modules/telegram-reports.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_reports', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type', 64);               // ключ типу з ReportRegistry (conversions, ...)
            $table->boolean('enabled')->default(true);
            $table->json('times');                    // ["08:00", "21:05"]
            $table->string('timezone', 64)->default('Europe/Kyiv');
            $table->json('options')->nullable();      // параметри типу (наприклад day = previous|today)
            $table->timestamps();
        });

        Schema::create('position_telegram_report', function (Blueprint $table) {
            $table->foreignId('telegram_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('position_id')->constrained()->cascadeOnDelete();
            $table->primary(['telegram_report_id', 'position_id']);
        });

        Schema::create('telegram_report_user', function (Blueprint $table) {
            $table->foreignId('telegram_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['telegram_report_id', 'user_id']);
        });

        Schema::create('telegram_report_sends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('telegram_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('slot_at')->nullable();  // запланований час (UTC); null = ручна/тестова відправка
            $table->string('kind', 16)->default('schedule'); // schedule | manual | test
            $table->string('status', 16);              // sent | failed | skipped
            $table->string('error')->nullable();
            $table->timestamps();

            $table->index(['telegram_report_id', 'slot_at']);
        });

        // Звіти керівнику компанії (власник і помічник; рішення власника 06.12.2026, замість розкладу conversions:report).
        $position = DB::table('positions')->where('key', 'company_head')->value('id');

        foreach ([
            // Власник: один звіт о 08:00 для обох; проміжний вимкнено, лишається рядком, щоб увімкнути за потреби.
            ['Конверсії Google Ads за вчора', '08:00', 'previous', true],
            ['Конверсії Google Ads за сьогодні (проміжний)', '21:05', 'today', false],
        ] as [$name, $time, $day, $enabled]) {
            $id = DB::table('telegram_reports')->insertGetId([
                'name' => $name,
                'type' => 'conversions',
                'enabled' => $enabled,
                'times' => json_encode([$time]),
                'timezone' => 'Europe/Oslo',
                'options' => json_encode(['day' => $day]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($position) {
                DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $position]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_report_sends');
        Schema::dropIfExists('telegram_report_user');
        Schema::dropIfExists('position_telegram_report');
        Schema::dropIfExists('telegram_reports');
    }
};
