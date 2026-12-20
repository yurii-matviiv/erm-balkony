<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Причини скасування заявок (статус «Скасовано»). Така сама назва й колонки, як у старій CRM (lead_cancellations).
 * applied = 0 — причина вказана, але заявку ще не скасовано; applied = 1 — заявку скасовано з цією причиною.
 * Заповнюється синхронізацією зі старої CRM (LeadCancellationsSyncMapper).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lead_cancellations')) {
            return;
        }

        Schema::create('lead_cancellations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->unsignedBigInteger('lead_id')->index();
            $table->string('reason', 30)->index();
            $table->unsignedInteger('competitor_cost')->nullable();
            $table->string('competitor_name', 150)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('applied')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_cancellations');
    }
};
