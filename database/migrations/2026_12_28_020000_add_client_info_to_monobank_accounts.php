<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Кому належить ключ за даними банку: ім’я власника і всі його рахунки (тип, валюта, IBAN). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monobank_accounts', function (Blueprint $table) {
            $table->string('client_name')->nullable()->after('edrpou');
            $table->json('bank_accounts')->nullable()->after('accounts');
        });
    }

    public function down(): void
    {
        Schema::table('monobank_accounts', function (Blueprint $table) {
            $table->dropColumn(['client_name', 'bank_accounts']);
        });
    }
};
