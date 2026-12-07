<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Рішення власника 07.12.2026: таблиця підтверджень (надіслано/підтверджено) не потрібна. Кнопка «ОК» у тесті тепер
 * рахується лише в активності (telegram_bot_events). Звіти й підтвердження нічого в цю таблицю не писали.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('telegram_confirmations');
    }

    public function down(): void
    {
        Schema::create('telegram_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32)->default('test');
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('text');
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedSmallInteger('reminders_count')->default(0);
            $table->timestamp('last_reminded_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'confirmed_at']);
        });
    }
};
