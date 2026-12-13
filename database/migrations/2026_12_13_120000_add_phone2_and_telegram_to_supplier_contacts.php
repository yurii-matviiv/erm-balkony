<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Канали зв'язку контакту постачальника: додатковий телефон і Telegram (номер телефону або @нік).
 * Viber (вже було) тепер теж вважається номером телефону. У старій CRM цих полів немає, синк їх не торкається.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_contacts', function (Blueprint $table) {
            $table->string('phone2', 30)->nullable()->after('phone');
            $table->string('telegram', 50)->nullable()->after('viber');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_contacts', function (Blueprint $table) {
            $table->dropColumn(['phone2', 'telegram']);
        });
    }
};
