<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Вносить 12 компаній, які ми ще лише досліджуємо як майбутніх постачальників вікон (is_active = false).
 * Дані їдуть на хостинг разом із деплоєм (локальна база на хостинг не копіюється).
 *
 * Безпечно запускати повторно: компанія, що вже є в базі (за назвою), не дублюється — їй лише
 * дописуються сайт і пошта, якщо їх не було; значення is_active у наявних НЕ змінюється.
 * «Вікно-Україна» — це вже наявний у базі постачальник «Вікно Україна» (match).
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $items = [
            ['name' => 'Darwin Ukraine', 'website' => 'https://darwin.ua/to-be-a-dealer/', 'email' => 'callcenter@darwin.ua'],
            ['name' => 'Дизайн Пласт', 'website' => 'https://design-plast.kiev.ua/ua/contacts', 'email' => 'design-plast@i.ua'],
            ['name' => 'Вікно-Україна', 'match' => 'Вікно Україна', 'website' => 'https://viknoukraina.com.ua/', 'email' => 'vvikno@ukr.net'],
            ['name' => 'Alpha Plast', 'website' => 'https://alphaplast.ua/', 'form' => 'https://alphaplast.ua/rfp'],
            ['name' => 'Крона', 'website' => 'https://okna-krona.com.ua/kontakti/', 'email' => 'light@krona-okna.net'],
            ['name' => 'Північ-Вікна', 'website' => 'https://pivnich-vikna.com.ua/uk/32-kontakty', 'email' => 'kas@pivnich-vikna.com.ua'],
            ['name' => 'Конструкт-АЛ', 'website' => 'https://konstruktal.com.ua/kontakty', 'email' => 'office@konstruktal.com.ua'],
            ['name' => 'ГВФ-БУД', 'website' => 'https://vikna-gwf.com/', 'email' => 'office@vikna-gwf.com'],
            ['name' => 'Скалько / Імперія вікон', 'website' => 'https://imperia-okon.com.ua/', 'email' => 'imperiaskalko@gmail.com'],
            ['name' => 'Атлантіка', 'website' => 'https://atlantika.kiev.ua/kontakty/', 'email' => 'atlantika.okna@gmail.com'],
            ['name' => 'Стандарт Вікна', 'website' => 'https://standartvikna.com.ua/uk/contact', 'email' => 'balkon@standartvikna.com.ua'],
            ['name' => 'Вікна-Прок', 'website' => 'https://www.vikna-prok.com.ua/', 'form' => 'https://www.vikna-prok.com.ua/contacts/'],
        ];

        foreach ($items as $item) {
            $existing = DB::table('suppliers')->where('name', $item['match'] ?? $item['name'])->first();

            if ($existing) {
                $id = $existing->id;
                DB::table('suppliers')->where('id', $id)->update(array_filter([
                    'website' => blank($existing->website) ? $item['website'] : null,
                    'request_form_url' => blank($existing->request_form_url) ? ($item['form'] ?? null) : null,
                ]) + ['updated_at' => $now]);
            } else {
                $id = DB::table('suppliers')->insertGetId([
                    'name' => $item['name'],
                    'is_active' => false,
                    'website' => $item['website'],
                    'request_form_url' => $item['form'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if (! empty($item['email'])
                && ! DB::table('supplier_contacts')->where('supplier_id', $id)->where('email', $item['email'])->exists()) {
                DB::table('supplier_contacts')->insert([
                    'supplier_id' => $id,
                    'name' => 'Загальна пошта',
                    'email' => $item['email'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Внесені дані не видаляємо автоматично: після ручних правок це могло б знищити роботу.
    }
};
