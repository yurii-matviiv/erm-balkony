<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Повторна заявка успадковує рекламне джерело попередньої заявки цього клієнта.
 *  - inherited_from_lead_id: з якої заявки скопійовано gclid/UTM (NULL = власні дані заявки);
 *  - click_at: коли був перший клік (Google приймає gclid до 90 днів від кліку, тож відлік — від цієї дати).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_marketing_data', function (Blueprint $table): void {
            $table->unsignedBigInteger('inherited_from_lead_id')->nullable()->after('lead_id')
                ->comment('Заявка, з якої успадковано gclid/UTM (повторне звернення); NULL — власні дані');
            $table->dateTime('click_at')->nullable()->after('inherited_from_lead_id')
                ->comment('Дата першого кліку по рекламі (для успадкованих — з першої заявки)');
            $table->index('inherited_from_lead_id');
        });
    }

    public function down(): void
    {
        Schema::table('lead_marketing_data', function (Blueprint $table): void {
            $table->dropIndex(['inherited_from_lead_id']);
            $table->dropColumn(['inherited_from_lead_id', 'click_at']);
        });
    }
};
