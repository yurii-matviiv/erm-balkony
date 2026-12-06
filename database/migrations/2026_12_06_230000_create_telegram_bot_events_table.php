<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Активність працівника з ботом «АІ-помічник БТВ», одна таблиця для всіх звітів і повідомлень:
 * message = бот надіслав повідомлення, click = працівник натиснув кнопку/посилання. docs/modules/telegram-reports.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);                 // message | click
            $table->string('source', 64)->nullable();   // тип звіту (conversions, missed_calls...) або confirmation
            $table->string('subject')->nullable();      // що відкрив: шлях у ERM чи посилання
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'kind', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_events');
    }
};
