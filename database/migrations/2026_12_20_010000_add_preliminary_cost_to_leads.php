<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Попередня вартість заявки, грн (вартість попереднього розрахунку, яку менеджер озвучив чи надіслав клієнту).
 * Той самий сенс, що в старій CRM: leads.preliminary_cost (INT UNSIGNED NULL). NULL = не вказано.
 * Синхронізується зі старої CRM у LeadsSyncMapper.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('leads', 'preliminary_cost')) {
            return;
        }

        Schema::table('leads', function (Blueprint $table): void {
            $table->unsignedInteger('preliminary_cost')->nullable()->after('advance_calculation3');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropColumn('preliminary_cost');
        });
    }
};
