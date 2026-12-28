<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monobank (особистий API, ключ X-Token): по одному підключенню на ФОПа і збережені операції.
 * Операції зберігаються в базі, бо банк дозволяє лише 1 запит на 60 секунд і не більше 31 доби за раз.
 * Акаунти одразу створюються для тих самих ФОПів, що є в Приват24, без ключів. docs/modules/integrations.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monobank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('display_name');
            $table->string('edrpou', 20)->nullable();
            $table->text('token')->nullable();            // зашифрований (cast encrypted)
            $table->boolean('is_active')->default(true);
            $table->json('accounts')->nullable();         // гривневі рахунки ФОП з банку і стан завантаження
            $table->timestamp('info_synced_at')->nullable();
            $table->timestamp('requested_at')->nullable(); // останній запит виписки (обмеження банку)
            $table->timestamp('synced_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('monobank_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('monobank_account_id')->constrained('monobank_accounts')->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->timestamp('occurred_at')->index();
            $table->bigInteger('amount');                  // копійки; від'ємна = списання
            $table->bigInteger('balance')->nullable();     // копійки, залишок після операції
            $table->string('iban', 34)->nullable();        // наш рахунок
            $table->text('description')->nullable();
            $table->text('comment')->nullable();
            $table->string('counter_name')->nullable();
            $table->string('counter_iban', 34)->nullable();
            $table->boolean('hold')->default(false);
            $table->timestamps();
            $table->unique(['monobank_account_id', 'external_id']);
        });

        foreach (DB::table('privatbank_accounts')->orderBy('id')->get() as $fop) {
            DB::table('monobank_accounts')->insert([
                'user_id' => $fop->user_id,
                'display_name' => $fop->display_name,
                'edrpou' => $fop->edrpou,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('monobank_transactions');
        Schema::dropIfExists('monobank_accounts');
    }
};
