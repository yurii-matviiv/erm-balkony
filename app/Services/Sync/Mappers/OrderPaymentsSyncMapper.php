<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу на нову базу (див. docs/LEGACY-CLEANUP.md).

namespace App\Services\Sync\Mappers;

use App\Services\Sync\AbstractSyncMapper;
use Illuminate\Support\Facades\DB;

/**
 * Syncs `orders_payments` (old CRM) -> `order_payments` (new system).
 *
 * Only rows that can be matched to a synced order are imported — if the
 * order wasn't synced (because its client was missing), the payment row is
 * skipped too (same pattern as every other mapper that depends on a prior
 * run). Must run AFTER OrdersSyncMapper.
 *
 * `payer_name` is resolved at sync time as a plain string so the display
 * never needs extra JOINs later (see create_order_payments_table migration
 * docblock for the full payer_type -> table mapping logic).
 *
 * The old `category = 'salary'` rows are NOT skipped — they're synced and
 * stored normally, but the EditOrder view filters them out of the main
 * payments display (same behaviour as the old CRM's `getOrderPayments()`
 * which excluded them from the order page's payment table). They'll be
 * visible in the future Зарплата module.
 */
class OrderPaymentsSyncMapper extends AbstractSyncMapper
{
    protected int $quickRows = 1500;

    public function key(): string
    {
        return 'order_payments';
    }

    public function label(): string
    {
        return 'Оплати замовлень';
    }

    public function oldTable(): string
    {
        return 'orders_payments';
    }

    /**
     * The EXACT complement of GeneralExpensesSyncMapper::legacyQuery():
     * general rows (user_type expense/office WITHOUT an order) belong to
     * the expenses table and must never enter order_payments — without
     * this exclusion the annulled-import change pulled ~1.5k general
     * expenses in as grey duplicates. Every old row is handled by exactly
     * ONE of the two payment mappers.
     */
    protected function legacyQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::connection('legacy')
            ->table($this->oldTable())
            ->where(function ($q) {
                $q->whereNotIn('user_type', ['expense', 'office'])
                    ->orWhere('order_id', '>', 0);
            });
    }

    public function newTable(): string
    {
        return 'order_payments';
    }

    public function fieldMap(): array
    {
        return [
            ['old' => 'id', 'new' => 'legacy_id', 'note' => 'технічне поле, для повторної синхронізації без дублів'],
            ['old' => 'order_id', 'new' => 'order_id', 'note' => 'переводиться через orders.legacy_id; якщо замовлення не знайдено — рядок пропускається'],
            ['old' => 'type', 'new' => 'direction', 'note' => 'income/outgo — перейменовано, щоб не конфліктувати з Laravel reserved words'],
            ['old' => 'user_type', 'new' => 'payer_type', 'note' => 'client/supplier/installer/gauger/expense/office'],
            ['old' => 'user_id_by_type (supplier)', 'new' => 'supplier_id', 'note' => 'для user_type=supplier та способів to_supplier/from_balance; через suppliers.legacy_id (для звіту «Оборот постачальників»)'],
            ['old' => 'user_id_by_type (resolved)', 'new' => 'payer_name', 'note' => 'ім\'я клієнта/постачальника/монтажника — визначається при синку, зберігається як рядок'],
            ['old' => 'method', 'new' => 'payment_method', 'note' => 'cash/cashless/card/courier/installer/to_supplier/from_balance'],
            ['old' => 'amount', 'new' => 'amount', 'note' => 'копіюється як є'],
            ['old' => 'status', 'new' => 'status', 'note' => 'received/sent/pending'],
            ['old' => 'category', 'new' => 'category', 'note' => 'salary / order / office / null — для майбутнього модуля Зарплата'],
            ['old' => 'comment', 'new' => 'comment', 'note' => 'копіюється як є'],
            ['old' => 'date_create', 'new' => 'paid_at', 'note' => 'дата проведення оплати'],
            ['old' => 'date_receiving', 'new' => 'received_at', 'note' => 'дата підтвердження отримання'],
            ['old' => 'privatbank_num', 'new' => 'privatbank_num', 'note' => 'для майбутньої Приватбанк-інтеграції'],
            ['old' => 'fop_account', 'new' => 'fop_account_legacy_id', 'note' => 'raw ID ФОП-рахунку зі старої системи — FK з\'явиться в модулі "наші юридичні особи"'],
            ['old' => 'user_id', 'new' => 'created_by', 'note' => 'автор платежу ("хто редагує" в старій БД) — через users.legacy_id; авторство зберігається і для історії'],
            ['old' => '—', 'new' => 'classification_status', 'note' => 'classified, якщо рядок проходить чіткі правила нової структури; інакше unsorted — черга ручного розбору на сторінці "Платежі"'],
        ];
    }

    protected function transformRow(array $oldRow): array
    {
        $orderId = DB::table('orders')
            ->where('legacy_id', $oldRow['order_id'])
            ->value('id');

        // No resolvable order (the bank-import bot wrote the invoice-
        // series prefix "9126" into order_id, or the order was skipped by
        // sync): do NOT drop the row. Per explicit user decision these
        // are imported into the "Анульовані" group — order_id = NULL,
        // status 'canceled' (excluded from every total, analytics counts
        // only 'received'), classification 'annulled'. Void, don't
        // delete: the audit trail stays visible and re-linkable by hand.
        $annulled = $orderId === null;

        // Баланс у постачальника: в обох способах user_id_by_type — це suppliers.id.
        // У «Клієнт → постачальнику» user_type = client, тож ім'я клієнта беремо із замовлення (нижче),
        // інакше за номером постачальника підставився б випадковий клієнт.
        $method = (string) ($oldRow['method'] ?? '');
        $viaBalance = in_array($method, ['to_supplier', 'from_balance'], true);

        $payerName = $method === 'to_supplier' ? null : $this->resolvePayerName(
            (string) ($oldRow['user_type'] ?? ''),
            (int) ($oldRow['user_id_by_type'] ?? 0),
        );

        // Old rows usually carry user_id_by_type=0 — the counterparty is
        // implied by the ORDER, not stored on the payment row. Resolve
        // names through the order instead: client via orders.client_id,
        // installer via orders.installer_id, gauger via orders.surveyor_id
        // (the same "surveyor is the crew's responsible" mapping used by
        // OrdersSyncMapper).
        if ($payerName === null && $orderId !== null) {
            $payerName = match ($oldRow['user_type'] ?? '') {
                'client' => DB::table('orders')
                    ->join('clients', 'clients.id', '=', 'orders.client_id')
                    ->where('orders.id', $orderId)
                    ->selectRaw("trim(concat_ws(' ', clients.last_name, clients.first_name, clients.middle_name)) as full_name")
                    ->value('full_name') ?: null,
                'installer' => DB::table('orders')
                    ->join('users', 'users.id', '=', 'orders.installer_id')
                    ->where('orders.id', $orderId)
                    ->value('users.name'),
                'gauger' => DB::table('orders')
                    ->join('users', 'users.id', '=', 'orders.surveyor_id')
                    ->where('orders.id', $orderId)
                    ->value('users.name'),
                default => null,
            };
        }

        return [
            'order_id'             => $orderId,
            'direction'            => $oldRow['type'] ?? 'income',
            'payer_type'           => $oldRow['user_type'] ?? '',
            'payer_name'           => $payerName,
            // Явний зв'язок із постачальником: старий user_id_by_type = suppliers.id = наш legacy_id.
            'supplier_id'          => ((($oldRow['user_type'] ?? '') === 'supplier' || $viaBalance) && (int) ($oldRow['user_id_by_type'] ?? 0) > 0)
                ? DB::table('suppliers')->where('legacy_id', (int) $oldRow['user_id_by_type'])->value('id')
                : null,
            'payment_method'       => $oldRow['method'] ?? null,
            'amount'               => (float) ($oldRow['amount'] ?? 0),
            'status'               => $annulled ? 'canceled' : ($oldRow['status'] ?? 'received'),
            'classification_status'=> $annulled ? 'annulled' : $this->classify($oldRow, $payerName),
            'category'             => $oldRow['category'] ?: null,
            'comment'              => $oldRow['comment'] ?: null,
            'created_by'           => $this->resolveCreatedBy($oldRow),
            'paid_at'              => $this->sanitizeDate($oldRow['date_create'] ?? null),
            'received_at'          => $this->sanitizeDate($oldRow['date_receiving'] ?? null),
            'privatbank_num'       => $oldRow['privatbank_num'] ?: null,
            'fop_account_legacy_id'=> $oldRow['fop_account'] ?: null,
            // Гроші балансу постачальника не проходять через наші ФОП-рахунки.
            'fop_account_id'       => $viaBalance ? null : $this->resolveFopAccountId($oldRow, $orderId),
            'created_at'           => $this->sanitizeDate($oldRow['date_create'] ?? null) ?? now(),
            'updated_at'           => now(),
        ];
    }

    /**
     * The oldest rows carry MySQL zero-dates ('0000-00-00 00:00:00'):
     * strtotime() turns them into '-0001-11-30', which the strict new DB
     * rejects — this silently skipped 151 early payments. Zero/broken
     * dates become NULL.
     */
    private function sanitizeDate(?string $value): ?string
    {
        if (blank($value) || str_starts_with($value, '0000-00-00')) {
            return null;
        }

        $ts = strtotime($value);

        return $ts !== false && $ts > 0 ? date('Y-m-d', $ts) : null;
    }

    /**
     * FOP account (privatbank_accounts) — user decision, 2026-07-07:
     *   1. old fop_account holds the old users.id of the FOP owner
     *      (35 Рабченюк / 47 Смірнова / 60 Пижанова) → that user's FOP;
     *   2. anything else (NULL/0, or a user without an own FOP — old ids
     *      1, 68) → the FOP of the ORDER'S MANAGER;
     *   3. manager has no own FOP either → NULL ("не визначено").
     * Cash/cashless remains a separate axis (payment_method) — this field
     * answers "whose books", not "how paid".
     */
    private function resolveFopAccountId(array $oldRow, ?int $orderId): ?int
    {
        $byOldUserId = function (?int $oldUserId): ?int {
            if (! $oldUserId) {
                return null;
            }

            $userId = DB::table('users')->where('legacy_id', $oldUserId)->value('id');

            return $userId
                ? DB::table('privatbank_accounts')->where('user_id', $userId)->value('id')
                : null;
        };

        // 1. Explicit FOP owner marker on the payment row.
        $accountId = $byOldUserId((int) ($oldRow['fop_account'] ?? 0));

        if ($accountId !== null) {
            return $accountId;
        }

        // 2. Fall back to the order's manager.
        if ($orderId !== null) {
            $managerId = DB::table('orders')->where('id', $orderId)->value('manager_id');

            if ($managerId) {
                return DB::table('privatbank_accounts')->where('user_id', $managerId)->value('id');
            }
        }

        return null;
    }

    /**
     * Author of the payment. Old `user_id` (DB comment: "хто редагує") is
     * the old users.id, which equals users.legacy_id here — see CLAUDE.md
     * "Платежі — принципи", принцип 4.
     */
    private function resolveCreatedBy(array $oldRow): ?int
    {
        $oldUserId = (int) ($oldRow['user_id'] ?? 0);

        if ($oldUserId <= 0) {
            return null;
        }

        return DB::table('users')->where('legacy_id', $oldUserId)->value('id');
    }

    /**
     * classification_status is written on first INSERT only (excluded
     * from the on-duplicate update list): a human's manual verdict on the
     * "Платежі" page (розібрано / анульовано) must survive the every-
     * minute auto-sync — same protection pattern as passwords in
     * UsersSyncMapper. Annulled rows also keep status='canceled' stable,
     * because they are recomputed as annulled on every pass anyway
     * (their order stays unresolvable).
     */
    protected function persistRow(array $newData, array $oldRow, bool $existed): ?int
    {
        DB::table($this->newTable())->upsert(
            [$newData],
            ['legacy_id'],
            array_values(array_diff(array_keys($newData), ['classification_status'])),
        );

        return DB::table($this->newTable())
            ->where('legacy_id', $newData['legacy_id'])
            ->value('id');
    }

    /**
     * Migration-time classification (принцип 2, CLAUDE.md "Платежі —
     * принципи"): 'classified' only when the row confidently fits the new
     * structure by its FIELDS; everything else is 'unsorted' and waits in
     * the "Не розібрані" queue of the "Платежі" page. Comments are NOT
     * consulted here — per the same principle they are the last resort
     * and only for explicit one-off migration rules added later.
     */
    private function classify(array $oldRow, ?string $payerName): string
    {
        $payerType = (string) ($oldRow['user_type'] ?? '');
        $method = (string) ($oldRow['method'] ?? '');

        // Internal transfers between own accounts are a well-defined
        // technical category — nothing to sort manually.
        if (($oldRow['category'] ?? null) === 'between_accounts') {
            return 'classified';
        }

        // Order-linked salary rows (payer_type=expense, category=salary):
        // deliberately synced into order_payments for the future Зарплата
        // module (see class docblock) — 'salary' IS their correct
        // classification, nothing to sort by hand.
        if (($oldRow['user_type'] ?? '') === 'expense'
            && ($oldRow['category'] ?? null) === 'salary') {
            return 'classified';
        }

        // A clean order payment: we know who paid/was paid and how. The
        // AMOUNT is deliberately NOT a criterion (per explicit user
        // feedback): 'unsorted' means "the system can't place this row in
        // the new structure", and a zero-sum cancelled invoice is a
        // perfectly understood record — client, order, direction, status
        // are all known. For 'client' rows the counterparty is implied by
        // the order itself (every synced payment HAS a matched order —
        // rows without one are skipped), so no resolved name is required;
        // supplier/installer/gauger rows must resolve to a real entity.
        $cleanPayer = $payerType === 'client'
            || (in_array($payerType, ['supplier', 'installer', 'gauger'], true) && $payerName !== null);

        $cleanMethod = in_array($method, ['cash', 'cashless', 'card', 'courier', 'installer', 'to_supplier', 'from_balance'], true);

        if ($cleanPayer && $cleanMethod) {
            return 'classified';
        }

        return 'unsorted';
    }

    /**
     * Resolve the human-readable name for the payer/payee at sync time.
     *
     * The old `user_id_by_type` is the PRIMARY KEY of the entity in its
     * OWN old-system table (not a legacy_id — the field literally stores
     * the old `clients.id`, `suppliers.id`, or `users.id` directly).
     */
    private function resolvePayerName(string $payerType, int $oldIdByType): ?string
    {
        if ($oldIdByType <= 0) {
            return null;
        }

        return match ($payerType) {
            // clients.id in the old system = legacy_id in ours
            'client' => DB::table('clients')
                ->where('legacy_id', $oldIdByType)
                ->value('first_name'),

            // suppliers.id in the old system = legacy_id in ours
            'supplier' => DB::table('suppliers')
                ->where('legacy_id', $oldIdByType)
                ->value('name'),

            // users.id in the old system = legacy_id in ours
            'installer', 'gauger' => DB::table('users')
                ->where('legacy_id', $oldIdByType)
                ->value('name'),

            // expense/office rows don't have a specific named payee
            default => null,
        };
    }
}
