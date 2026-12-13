<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу на нову базу (див. docs/LEGACY-CLEANUP.md).

namespace App\Services\Sync\Mappers;

use App\Services\Sync\AbstractSyncMapper;
use Illuminate\Support\Facades\DB;

/**
 * Syncs `clients` (old CRM) -> `clients` (new system).
 *
 * Scope, on purpose:
 * - Only plain contact data is copied: name, phone, phone2, email, viber,
 *   address, comment, caller_type.
 * - The old single `name` field is written into `first_name` — NOT split
 *   into last/first/middle (that's a deliberately separate, later task —
 *   see move_name_to_first_name_on_clients_table migration). The new
 *   `clients` table has no `name` column at all anymore; `first_name` is
 *   the one real field this data lives in now, per explicit request (the
 *   old fallback-through-an-accessor design was confusing — "where is
 *   this actually stored?").
 * - `who_added_user_id` (old) becomes `manager_id` (new), but the raw old
 *   ID can't be reused as-is: new users have different IDs. We look up the
 *   new user by `legacy_id = who_added_user_id` and store ITS id. If that
 *   manager hasn't been synced yet (or never existed), manager_id is left
 *   null rather than failing the whole row — sync `users` first to get
 *   this filled in correctly.
 */
class ClientsSyncMapper extends AbstractSyncMapper
{
    public function key(): string
    {
        return 'clients';
    }

    public function label(): string
    {
        return 'Клієнти';
    }

    public function oldTable(): string
    {
        return 'clients';
    }

    public function newTable(): string
    {
        return 'clients';
    }

    public function fieldMap(): array
    {
        return [
            ['old' => 'id', 'new' => 'legacy_id', 'note' => 'технічне поле, для повторної синхронізації без дублів'],
            ['old' => 'name', 'new' => 'first_name', 'note' => 'старе єдине поле "ім\'я" пишеться в first_name як є, без розбиття на прізвище/ім\'я/по-батькові — це окрема майбутня задача'],
            ['old' => 'phone', 'new' => 'phone', 'note' => 'приводиться до 380XXXXXXXXX (Phone::normalize)'],
            ['old' => 'phone2', 'new' => 'phone2', 'note' => 'приводиться до 380XXXXXXXXX (Phone::normalize)'],
            ['old' => 'email', 'new' => 'email', 'note' => 'копіюється як є'],
            ['old' => 'viber', 'new' => 'viber', 'note' => 'приводиться до 380XXXXXXXXX (Phone::normalize)'],
            ['old' => 'address', 'new' => 'address', 'note' => 'копіюється як є'],
            ['old' => 'comment', 'new' => 'comment', 'note' => 'копіюється як є'],
            ['old' => 'caller_type', 'new' => 'caller_type', 'note' => 'клієнт / постачальник / спам / інше — копіюється як є (тип «Шукає роботу» є лише в новій ERM і синхронізацією не перезаписується)'],
            ['old' => 'who_added_user_id', 'new' => 'manager_id', 'note' => 'переводиться на новий ID через legacy_id; якщо менеджер ще не синхронізований — залишається пустим'],
            ['old' => 'created_at', 'new' => 'created_at', 'note' => 'дата створення зберігається оригінальна'],
        ];
    }

    /**
     * Preserve the old system's primary key as the new row's id — client IDs
     * appear in lead/order relations, so keeping the same numeric id avoids
     * broken cross-table references after migration. Same pattern as
     * OrdersSyncMapper::persistRow().
     */
    protected function persistRow(array $newData, array $oldRow, bool $existed): ?int
    {
        $explicitId = (int) $oldRow[$this->oldPrimaryKey];

        if ($existed) {
            // «Шукає роботу» (job_seeker) існує лише в новій ERM: стара CRM про нього не знає
            // і при кожній синхронізації затерла б його своїм значенням, тож не чіпаємо.
            if (DB::table($this->newTable())->where('legacy_id', $newData['legacy_id'])->value('caller_type') === 'job_seeker') {
                unset($newData['caller_type']);
            }

            DB::table($this->newTable())
                ->where('legacy_id', $newData['legacy_id'])
                ->update($newData);
        } else {
            DB::table($this->newTable())
                ->insert(array_merge(['id' => $explicitId], $newData));
        }

        return $explicitId;
    }

    protected function transformRow(array $oldRow): array
    {
        $managerId = null;

        if (! empty($oldRow['who_added_user_id'])) {
            $managerId = DB::table('users')
                ->where('legacy_id', $oldRow['who_added_user_id'])
                ->value('id');
        }

        // «Автовизначення: <місто>» goes to its own column; the real address stays empty.
        [$address, $autoAddress] = \App\Support\AutoAddress::split($oldRow['address'] ?? null);

        return [
            'first_name' => (string) ($oldRow['name'] ?? ''),
            'phone' => \App\Support\Phone::normalize($oldRow['phone'] ?? '') ?? '',
            'phone2' => \App\Support\Phone::normalize($oldRow['phone2'] ?? null),
            'email' => $oldRow['email'] ?? null,
            'viber' => \App\Support\Phone::normalize($oldRow['viber'] ?? null),
            'address' => $address,
            'auto_address' => $autoAddress,
            'comment' => $oldRow['comment'] ?? null,
            'caller_type' => $oldRow['caller_type'] ?? null,
            'manager_id' => $managerId,
            'created_at' => $oldRow['created_at'] ?? now(),
            'updated_at' => now(),
        ];
    }
}
