<?php

namespace App\Http\Controllers;

use App\Models\MonobankAccount;
use App\Models\MonobankTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Адрес для старої CRM: зарахування еквайрингу та витрати з ФОП-рахунків Monobank (docs/modules/integrations.md).
 * Лише читає з бази, у банк не ходить. Доступ за тим самим ключем, що й інші запити старої CRM
 * (TELEGRAM_LEGACY_API_KEY, заголовок X-Api-Key). Інші надходження (не еквайринг) не віддаються.
 */
class LegacyMonobankAcquiringController extends Controller
{
    private const DAYS = 30;

    public function __invoke(Request $request): JsonResponse
    {
        $expected = (string) config('telegram.legacy_api_key');

        if ($expected === '' || ! hash_equals($expected, (string) $request->header('X-Api-Key', ''))) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        // Рахунки з ключем, по яких банк уже віддав ФОП-рахунок. Номер ФОПа = номер користувача в старій CRM.
        $fops = MonobankAccount::query()->with('user')->get()
            ->filter(fn (MonobankAccount $a): bool => $a->hasToken() && filled($a->accounts) && $a->user?->legacy_id)
            ->mapWithKeys(fn (MonobankAccount $a): array => [$a->id => (int) $a->user->legacy_id]);

        $operations = MonobankTransaction::query()
            ->whereIn('monobank_account_id', $fops->keys())
            ->where('amount', '>', 0)
            ->where('comment', 'like', '%еквайринг%')
            ->where('occurred_at', '>=', now()->subDays(self::DAYS))
            ->orderBy('occurred_at')
            ->get()
            ->map(function (MonobankTransaction $t) use ($fops): array {
                $net = round($t->amount / 100, 2);
                // «Загалом 4 грн. Комісія банку 0.04 грн.»: скільки заплатив клієнт і скільки взяв банк.
                $gross = preg_match('/Загалом ([\d.]+) грн/u', (string) $t->comment, $m) ? (float) $m[1] : $net;

                return [
                    'id'      => $t->external_id,
                    'fop'     => $fops[$t->monobank_account_id],
                    'time'    => $t->occurred_at->copy()->timezone('Europe/Kyiv')->format('Y-m-d H:i:s'),
                    'gross'   => $gross,
                    'fee'     => round($gross - $net, 2),
                    'net'     => $net,
                    'comment' => (string) $t->comment,
                ];
            })
            ->values();

        // Усі списання з ФОП-рахунку: постачальники, монтажники, перекази на картку.
        $outgoing = MonobankTransaction::query()
            ->whereIn('monobank_account_id', $fops->keys())
            ->where('amount', '<', 0)
            ->where('occurred_at', '>=', now()->subDays(self::DAYS))
            ->orderBy('occurred_at')
            ->get()
            ->map(function (MonobankTransaction $t) use ($fops): array {
                $sum = round(-$t->amount / 100, 2);

                return [
                    'id'           => $t->external_id,
                    'fop'          => $fops[$t->monobank_account_id],
                    'time'         => $t->occurred_at->copy()->timezone('Europe/Kyiv')->format('Y-m-d H:i:s'),
                    'gross'        => $sum,
                    'fee'          => 0,
                    'net'          => $sum,
                    'counterparty' => mb_substr((string) ($t->counter_name ?: $t->description), 0, 255),
                    // Призначення платежу; у переказів на картку його немає, тоді опис банку.
                    'comment'      => (string) ($t->comment ?: $t->description),
                ];
            })
            ->values();

        return response()
            ->json(['fops' => $fops->values(), 'operations' => $operations, 'outgoing' => $outgoing])
            ->header('Cache-Control', 'no-store');
    }
}
