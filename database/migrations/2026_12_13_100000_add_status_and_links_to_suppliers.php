<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Нові поля постачальника, яких НЕМАЄ в старій CRM (тому синхронізація їх ніколи не торкається):
 * - is_active: «працюємо з ним» (true) чи це лише інформаційна картка / постачальник у дослідженні (false);
 * - website: сайт компанії;
 * - request_form_url: посилання на форму запиту (коли в компанії немає пошти).
 * Усі наявні постачальники лишаються активними (це реальні партнери).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('notes');
            $table->string('website', 500)->nullable()->after('is_active');
            $table->string('request_form_url', 500)->nullable()->after('website');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['is_active', 'website', 'request_form_url']);
        });
    }
};
