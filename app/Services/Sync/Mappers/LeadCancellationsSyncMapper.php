<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу.

namespace App\Services\Sync\Mappers;

use App\Services\Sync\AbstractSyncMapper;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Syncs `lead_cancellations` (old CRM) -> `lead_cancellations`. Must run AFTER LeadsSyncMapper:
 * лід у новій ERM має той самий id, що й у старій CRM (LeadsSyncMapper::persistRow), тому lead_id переноситься як є,
 * але рядок пропускається, якщо ліда в новій ERM немає.
 *
 * Таблиці в старій БД на хостингу може ще не бути (її створюють вручну) — тоді мапер просто нічого не переносить,
 * а решта синхронізації працює як звичайно.
 */
class LeadCancellationsSyncMapper extends AbstractSyncMapper
{
    public function key(): string
    {
        return 'lead_cancellations';
    }

    public function label(): string
    {
        return 'Причини скасування заявок';
    }

    public function oldTable(): string
    {
        return 'lead_cancellations';
    }

    public function newTable(): string
    {
        return 'lead_cancellations';
    }

    public function fieldMap(): array
    {
        return [
            ['old' => 'id', 'new' => 'legacy_id', 'note' => 'технічне поле, для повторної синхронізації без дублів'],
            ['old' => 'lead_id', 'new' => 'lead_id', 'note' => 'id ліда однаковий у старій і новій системі; рядок пропускається, якщо ліда в новій ERM немає'],
            ['old' => 'reason', 'new' => 'reason', 'note' => 'код причини (more_expensive, terms, product, no_crew, no_answer, other) — підписи див. LeadCancellation::reasonOptions()'],
            ['old' => 'competitor_cost', 'new' => 'competitor_cost', 'note' => 'вартість у конкурента, грн (лише для причини «Дорожче»)'],
            ['old' => 'competitor_name', 'new' => 'competitor_name', 'note' => 'назва конкурента, необов\'язково'],
            ['old' => 'user_id', 'new' => 'user_id', 'note' => 'менеджер, який скасував; через users.legacy_id'],
            ['old' => 'client_days', 'new' => 'client_days', 'note' => 'за скільки днів клієнт хотів виконання (причина «Не влаштували терміни»)'],
            ['old' => 'created_at', 'new' => 'created_at', 'note' => 'коли вказано причину'],
        ];
    }

    private function legacyTableExists(): bool
    {
        try {
            return Schema::connection('legacy')->hasTable($this->oldTable());
        } catch (\Throwable) {
            return false;
        }
    }

    public function oldCount(): int
    {
        return $this->legacyTableExists() ? parent::oldCount() : 0;
    }

    public function oldRecords(int $page, int $perPage): LengthAwarePaginator
    {
        if (! $this->legacyTableExists()) {
            return new LengthAwarePaginator([], 0, $perPage, $page, ['pageName' => 'old_page']);
        }

        return parent::oldRecords($page, $perPage);
    }

    public function run(bool $quick = false): array
    {
        if (! $this->legacyTableExists()) {
            return ['created' => 0, 'updated' => 0, 'skipped' => 0];
        }

        return parent::run($quick);
    }

    protected function transformRow(array $oldRow): array
    {
        $leadId = (int) $oldRow['lead_id'];

        if (! DB::table('leads')->where('id', $leadId)->exists()) {
            throw new \RuntimeException("Cancellation #{$oldRow['id']}: lead #{$leadId} not in new ERM — skipping.");
        }

        return [
            'lead_id' => $leadId,
            'reason' => (string) $oldRow['reason'],
            'competitor_cost' => ! empty($oldRow['competitor_cost']) ? (int) $oldRow['competitor_cost'] : null,
            'competitor_name' => ! empty($oldRow['competitor_name']) ? $oldRow['competitor_name'] : null,
            'user_id' => ! empty($oldRow['user_id']) ? DB::table('users')->where('legacy_id', $oldRow['user_id'])->value('id') : null,
            'client_days' => ! empty($oldRow['client_days']) ? (int) $oldRow['client_days'] : null,
            'created_at' => $oldRow['created_at'] ?? now(),
            'updated_at' => now(),
        ];
    }
}
