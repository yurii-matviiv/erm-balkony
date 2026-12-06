<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Повідомлення, які працівники самі пишуть боту «АІ-помічник БТВ» (рішення власника 06.12.2026):
 * зберігаємо повністю, щоб згодом підключити ШІ-відповідача (docs/modules/telegram-reports.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_bot_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('chat_id', 32)->index();
            $table->string('direction', 8)->default('in'); // in = від людини, out = відповідь бота
            $table->string('kind', 32)->nullable(); // text, photo, voice, document, ...
            $table->text('text')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->json('payload')->nullable(); // сире повідомлення Telegram (file_id тощо)
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_bot_messages');
    }
};
