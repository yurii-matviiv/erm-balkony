<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ранкове привітання «Помічника БТВ» (рішення власника 18.12.2026): одне спільне привітання на день, текст пише AI.
 * Таблиця = «пам'ять» помічника: з неї беруться 10 останніх привітань (щоб не повторюватись) і вчорашній прогноз погоди
 * (для порівняння «тепліше/холодніше»). Звіт створюється ВИМКНЕНИМ: увімкнути на сторінці «Звіти в Telegram».
 * docs/modules/morning-greeting.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('morning_greetings', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->text('text');
            $table->string('topic', 30);
            $table->string('status', 20)->default('ready'); // ready: написав AI, fallback: запасний текст
            $table->json('facts')->nullable();              // погода (для порівняння завтра), матеріал теми, джерело
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->timestamps();
        });

        $id = DB::table('telegram_reports')->insertGetId([
            'name' => 'Ранкове привітання (АІ-помічник)',
            'type' => 'morning_greeting',
            'enabled' => false,
            'times' => json_encode(['10:00']),
            'timezone' => 'Europe/Kyiv',
            'options' => json_encode(['test_header' => false]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Усі, хто підключив бота: беремо всі посади (нова посада пізніше додається на сторінці звіту вручну).
        foreach (DB::table('positions')->pluck('id') as $positionId) {
            DB::table('position_telegram_report')->insert(['telegram_report_id' => $id, 'position_id' => $positionId]);
        }
    }

    public function down(): void
    {
        DB::table('telegram_reports')->where('type', 'morning_greeting')->delete();
        Schema::dropIfExists('morning_greetings');
    }
};
