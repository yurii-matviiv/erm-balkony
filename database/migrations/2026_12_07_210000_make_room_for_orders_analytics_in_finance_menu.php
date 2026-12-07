<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Звільняє позицію 2 у меню «Фінанси», щоб «Аналітика замовлень»
 * (App\Filament\Pages\Finance\OrdersAnalytics, navigationSort = 2) стояла
 * одразу під «Аналітикою рахунків» (позиція 1).
 *
 * Порядок пунктів меню для ролей зберігається в navigation_settings («Бокова панель»);
 * «Платежі» і «Платіжні правила» мали там 2 і 3, тож новий пункт із номером 2
 * ставав поруч із «Платежами» у довільному порядку. Зсуваємо їх на одиницю вниз.
 * Рядки з позицією 0/1 (не налаштовані вручну) не чіпаємо. Однаково на локальній
 * базі й на хостингу.
 */
return new class extends Migration
{
    private const ITEMS = [
        'App\\Filament\\Pages\\Finance\\Payments',
        'App\\Filament\\Pages\\Finance\\PaymentRules',
    ];

    public function up(): void
    {
        DB::table('navigation_settings')
            ->whereIn('item_key', self::ITEMS)
            ->where('item_sort', '>=', 2)
            ->increment('item_sort');
    }

    public function down(): void
    {
        DB::table('navigation_settings')
            ->whereIn('item_key', self::ITEMS)
            ->where('item_sort', '>=', 3)
            ->decrement('item_sort');
    }
};
