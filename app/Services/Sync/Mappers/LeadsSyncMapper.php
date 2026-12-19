<?php
// LEGACY-CLEANUP (файл): потрібен лише для синхронізації зі старою CRM. Видалити після повного переходу на нову базу (див. docs/LEGACY-CLEANUP.md).

namespace App\Services\Sync\Mappers;

use App\Models\Lead;
use App\Models\LeadServiceType;
use App\Services\Sync\AbstractSyncMapper;
use Illuminate\Support\Facades\DB;

/**
 * Syncs `leads` (old CRM, ~14k rows) into the new `leads` table plus a
 * 1:1 `lead_marketing_data` row — see that table's migration docblock for
 * why marketing/attribution data is a separate table from the lead
 * itself. `profile` (window profile, e.g. rehau_60) and
 * `advance_calculation1-3` (preliminary price) are deliberately NOT
 * migrated — they belong to the future "Замовлення" module, not a Lead;
 * the data isn't lost, it's still in the legacy DB during the parallel
 * run.
 *
 * Rows where the old `caller_type` is 'spam', 'other', or 'supplier' are
 * skipped entirely — same reasoning as the Client/Supplier split
 * elsewhere in this project: those were never real sales leads.
 *
 * `application_type` (new vs repeat) is computed the same way the live
 * "Додати заявку" form computes it: a lead is "repeat" if its client
 * already has an earlier Lead. Because rows are synced in ascending old-id
 * (i.e. chronological) order and each row is committed before the next is
 * processed, checking this DURING the sync correctly replays history.
 */
class LeadsSyncMapper extends AbstractSyncMapper
{
    protected int $quickRows = 1000;

    /**
     * @var array<string, string>
     */
    private const SERVICE_TYPE_MAP = [
        'window' => 'Вікна',
        'balcony' => 'Балкони',
        'window_in_cottage' => 'Вікна в котеджі',
        'window_repair' => 'Ремонт вікон',
        'glass_unit_replacement' => 'Заміна склопакета',
        'balcony_cladding' => 'Обшивка балкона',
        'balcony_with_takeout' => 'Балкон з виносом',
        'mosquito_net' => 'Сітки',
        'turnkey_balcony' => 'Балкон під ключ',
        'windowsill' => 'Підвіконня',
        'internal_roller_blinds' => 'Внутрішні ролети',
        // 'another_appeal' deliberately excluded — that old value meant
        // "repeat contact", not a service. application_type covers it now.
    ];

    /**
     * Old `source` enum -> new free-string source. call/office-visit are
     * the same 2 of our 3 manual options (referral has no old equivalent
     * here); everything else is a real historical marketing/telephony
     * channel, kept as-is for analytics even though today's "Додати
     * заявку" form doesn't offer them as choices yet.
     *
     * @var array<string, string>
     */
    private const SOURCE_MAP = [
        'call' => 'call',
        'office-visit' => 'office_visit',
        'binotel_chat' => 'binotel_chat',
        'site' => 'site',
        'fb_lid' => 'fb_lead_ads',
        'get_call_binotel' => 'binotel_call',
        'fb_chat' => 'fb_chat',
    ];

    /**
     * LEGACY-CLEANUP: мапа старих статусів тут потрібна, доки йде синхронізація; ConversionPlanner на неї більше не дивиться
     * напряму, лише на отримані stage/status.
     *
     * Old `status` enum -> new (stage, status, lost_reason). The old enum
     * mixed real pipeline stages with disqualification reasons — this is
     * a deliberate, lossy simplification; the raw value is preserved in
     * `legacy_status` so nothing is silently lost.
     *
     * @var array<string, array{0: string, 1: string, 2: ?string}>
     */
    private const STATUS_MAP = [
        'new' => ['new', 'open', null],
        'processing' => ['contacted', 'open', null],
        'zamir' => ['measurement_scheduled', 'open', null],
        'vizyt_ofis' => ['contacted', 'open', null],
        'for_later' => ['contacted', 'open', null],
        'accepted' => ['closing', 'won', null],
        'canceled' => ['new', 'lost', 'Скасовано (стара система)'],
        'not_targeted' => ['new', 'lost', 'Нецільовий лід (стара система)'],
        'another_city' => ['new', 'lost', 'Інше місто обслуговування (стара система)'],
        // NOT a lost reason — "рекламація" is a TYPE OF REQUEST (complaint
        // about an already-installed window), same dimension as "Вікна"/
        // "Балкони". Corrected after user feedback: this lead is active
        // work being handled, not a failed sale — see afterUpsert(), which
        // additionally tags it with the "Рекламація" service type.
        'reklamatsiya_amtech' => ['contacted', 'open', null],
        'propushcheno' => ['new', 'lost', 'Пропущено (стара система)'],
    ];

    public function key(): string
    {
        return 'leads';
    }

    public function label(): string
    {
        return 'Ліди (заявки)';
    }

    public function oldTable(): string
    {
        return 'leads';
    }

    public function newTable(): string
    {
        return 'leads';
    }

    public function fieldMap(): array
    {
        return [
            ['old' => 'id', 'new' => 'legacy_id', 'note' => 'технічне поле, для повторної синхронізації без дублів'],
            ['old' => 'client_id', 'new' => 'client_id', 'note' => 'переводиться на новий ID через clients.legacy_id; якщо клієнт не знайдений — рядок пропускається'],
            ['old' => 'who_added_user_id', 'new' => 'manager_id', 'note' => 'переводиться через users.legacy_id; якщо не знайдено — залишається пустим'],
            ['old' => 'source', 'new' => 'source', 'note' => 'call/office-visit копіюються як є (нормалізовано), решта — реальні маркетингові/телефонні канали, зберігаються для аналітики'],
            ['old' => 'order_type', 'new' => 'serviceTypes (pivot)', 'note' => 'мапиться на довідник lead_service_types; "another_appeal" пропускається (це не послуга)'],
            ['old' => 'status', 'new' => 'stage / status / lost_reason', 'note' => 'стара воронка розділяється на 3 нових поля — див. STATUS_MAP'],
            ['old' => 'status (raw)', 'new' => 'legacy_status', 'note' => 'оригінальне значення зберігається без змін для трасування'],
            ['old' => 'comment', 'new' => 'comment', 'note' => ''],
            ['old' => 'comment_callback', 'new' => 'comment_callback', 'note' => '"результат/дія: чому замовив або ні"'],
            ['old' => 'profile, advance_calculation1-3', 'new' => 'profile, advance_calculation1-3', 'note' => 'тип профілю і попередні розрахунки — є в картці ліда старої CRM'],
            ['old' => 'is_restoration_program', 'new' => 'is_restoration_program', 'note' => 'заявка йде по програмі «Відновлення»: пусто = не вказано, 1 = так, 0 = ні'],
            ['old' => 'restoration_status', 'new' => 'restoration_status', 'note' => 'статус заявки по програмі «Відновлення» (1–7), лише коли програма = 1; у старій БД до розділення полів статус був у is_restoration_program — такі рядки приводяться до нового вигляду'],
            ['old' => 'preliminary_cost', 'new' => 'preliminary_cost', 'note' => 'попередня вартість заявки, грн (вартість попереднього розрахунку, озвученого клієнту); пусто = не вказано. Якщо колонки ще немає в старій БД — переноситься як пусто'],
            ['old' => 'comment_call', 'new' => 'comment_call', 'note' => '"Що планую робити далі"'],
            ['old' => 'comment_sales_head', 'new' => 'comment_sales_head', 'note' => '"Звернути увагу!"'],
            ['old' => 'address', 'new' => 'site_street', 'note' => 'стара система зберігала повну адресу одним рядком — переноситься в site_street як є; менеджер може розбити на окремі поля вручну'],
            ['old' => 'caller_type', 'new' => '—', 'note' => "рядки з caller_type у ('spam','other','supplier') пропускаються — це не справжні ліди"],
            ['old' => 'utm_*, device, ip_address, gclid (раніше помилково читали gdid), gbraid, wbraid, site_source, form_*, referrer, referral_1-4', 'new' => 'lead_marketing_data (1:1)', 'note' => 'окрема таблиця'],
        ];
    }

    /**
     * Preserve the old system's primary key as the new row's id — lead IDs
     * appear in order relations and URLs, so keeping the same numeric id
     * avoids broken references after migration. Same pattern as
     * OrdersSyncMapper::persistRow().
     */
    protected function persistRow(array $newData, array $oldRow, bool $existed): ?int
    {
        $explicitId = (int) $oldRow[$this->oldPrimaryKey];

        if ($existed) {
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
        $callerType = $oldRow['caller_type'] ?? null;

        if (in_array($callerType, ['spam', 'other', 'supplier'], true)) {
            throw new \RuntimeException("Lead #{$oldRow['id']}: caller_type={$callerType}, not a real lead — skipping.");
        }

        $clientId = DB::table('clients')->where('legacy_id', $oldRow['client_id'])->value('id');

        if (! $clientId) {
            throw new \RuntimeException("Lead #{$oldRow['id']}: no matching client (legacy_id={$oldRow['client_id']}) — skipping.");
        }

        $managerId = null;

        if (! empty($oldRow['who_added_user_id'])) {
            $managerId = DB::table('users')->where('legacy_id', $oldRow['who_added_user_id'])->value('id');
        }

        $hasPriorLead = Lead::where('client_id', $clientId)->exists();

        $oldStatus = $oldRow['status'] ?? null;

        // «Програма Відновлення»: програма (NULL / 0 / 1) і окремий статус (1–7).
        // У старій БД до розділення полів статус лежав у самому is_restoration_program (1–7),
        // а колонки restoration_status ще не було — такі рядки приводимо до нового вигляду.
        $restorationProgram = isset($oldRow['is_restoration_program']) && $oldRow['is_restoration_program'] !== ''
            ? (int) $oldRow['is_restoration_program'] : null;
        $restorationStatus = isset($oldRow['restoration_status']) && $oldRow['restoration_status'] !== ''
            ? (int) $oldRow['restoration_status'] : null;
        if ($restorationProgram !== null && $restorationProgram >= 2 && $restorationStatus === null) {
            $restorationStatus = $restorationProgram;
        }
        if ($restorationProgram !== null && $restorationProgram >= 1) {
            $restorationProgram = 1;
        }
        if ($restorationProgram !== 1) {
            $restorationStatus = null;
        } elseif ($restorationStatus === null) {
            $restorationStatus = 1;
        }
        [$stage, $status, $lostReason] = self::STATUS_MAP[$oldStatus] ?? ['new', 'open', null];

        $comment = trim(implode("\n", array_filter([
            ! empty($oldRow['comment']) ? $oldRow['comment'] : null,
        ])));

        return [
            'client_id' => $clientId,
            'manager_id' => $managerId,
            'source' => self::SOURCE_MAP[$oldRow['source'] ?? ''] ?? 'unknown',
            'application_type' => $hasPriorLead ? 'repeat' : 'new',
            'stage' => $stage,
            'status' => $status,
            'lost_reason' => $lostReason,
            'legacy_status' => $oldStatus,
            'comment' => $comment !== '' ? $comment : null,
            // Kept separate (as in the old CRM list): "Що планую робити далі"
            // and "Звернути увагу!" are their own columns managers know.
            'comment_callback' => ! empty($oldRow['comment_callback']) ? $oldRow['comment_callback'] : null,
            'profile' => ! empty($oldRow['profile']) && $oldRow['profile'] !== 'null' ? $oldRow['profile'] : null,
            // «Програма Відновлення»: NULL (не вказано) / 0 / 1 і статус по програмі 1–7 (див. вище).
            'is_restoration_program' => $restorationProgram,
            'restoration_status' => $restorationStatus,
            'advance_calculation1' => ! empty($oldRow['advance_calculation1']) ? $oldRow['advance_calculation1'] : null,
            'advance_calculation2' => ! empty($oldRow['advance_calculation2']) ? $oldRow['advance_calculation2'] : null,
            'advance_calculation3' => ! empty($oldRow['advance_calculation3']) ? $oldRow['advance_calculation3'] : null,
            // Попередня вартість, грн (старої колонки на хостингу може ще не бути → пусто).
            'preliminary_cost' => isset($oldRow['preliminary_cost']) && is_numeric($oldRow['preliminary_cost']) && (int) $oldRow['preliminary_cost'] > 0
                ? (int) $oldRow['preliminary_cost'] : null,
            'comment_call' => ! empty($oldRow['comment_call']) ? $oldRow['comment_call'] : null,
            'comment_sales_head' => ! empty($oldRow['comment_sales_head']) ? $oldRow['comment_sales_head'] : null,
            // Old system stored the full site address as one string — we
            // write it into site_street as-is. The manager can split it
            // into city/house/apartment/floor manually if needed.
            // «Автовизначення» (hidden from managers). Новіші заявки: форма сайту пише його в окрему колонку
            // старої БД leads.auto_address. Старіші: текст «Автовизначення: <місто>» усередині address — відщеплюємо.
            'site_street' => \App\Support\AutoAddress::split($oldRow['address'] ?? null)[0],
            'auto_address' => $this->resolveAutoAddress($oldRow),
            'created_at' => $oldRow['created_at'] ?? now(),
            'updated_at' => now(),
        ];
    }

    /** Автоадреса: спершу окрема колонка старої БД auto_address (її може ще не бути), потім текст у address. */
    private function resolveAutoAddress(array $oldRow): ?string
    {
        $own = trim((string) ($oldRow['auto_address'] ?? ''));

        if ($own !== '') {
            // На випадок, якщо форма записала у колонку й префікс «Автовизначення: ».
            [$plain, $stripped] = \App\Support\AutoAddress::split($own);

            return $plain ?? $stripped;
        }

        return \App\Support\AutoAddress::split($oldRow['address'] ?? null)[1];
    }

    protected function afterUpsert(array $oldRow, int $newId): void
    {
        $serviceTypeNames = array_filter([
            self::SERVICE_TYPE_MAP[$oldRow['order_type'] ?? ''] ?? null,
            // The old `status` (not `order_type`!) value 'reklamatsiya_amtech'
            // is how complaints about already-installed windows were
            // flagged in the old system — re-tagged here as a service
            // type instead of a lost reason, see STATUS_MAP comment above.
            ($oldRow['status'] ?? null) === 'reklamatsiya_amtech' ? 'Рекламація' : null,
        ]);

        if ($serviceTypeNames !== []) {
            $serviceTypeIds = collect($serviceTypeNames)
                ->map(fn (string $name) => LeadServiceType::firstOrCreate(['name' => $name])->id)
                ->all();

            // syncWithoutDetaching, not sync(): a re-run of this sync must
            // never remove service types a manager added by hand later.
            Lead::find($newId)?->serviceTypes()->syncWithoutDetaching($serviceTypeIds);
        }

        // A gclid/utm written by the pre-send Binotel check (ClickIdResolver) must survive the
        // sync: the old CRM row may still have them empty, so keep the existing non-empty value.
        $kept = (array) (DB::table('lead_marketing_data')->where('lead_id', $newId)->first(
            ['gclid', 'gbraid', 'wbraid', 'utm_url', 'utm_source', 'utm_campaign', 'utm_medium', 'utm_term', 'utm_content']
        ) ?? []);
        $legacyOrKept = static function (?string $legacy, string $col) use ($kept): ?string {
            return ($legacy !== null && $legacy !== '') ? $legacy : (($kept[$col] ?? '') !== '' ? $kept[$col] : $legacy);
        };

        DB::table('lead_marketing_data')->upsert([[
            'lead_id' => $newId,
            'utm_url' => $legacyOrKept($oldRow['utm_url'] ?? null, 'utm_url'),
            'utm_source' => $legacyOrKept($oldRow['utm_source'] ?? null, 'utm_source'),
            'utm_campaign' => $legacyOrKept($oldRow['utm_campaign'] ?? null, 'utm_campaign'),
            'utm_medium' => $legacyOrKept($oldRow['utm_medium'] ?? null, 'utm_medium'),
            'utm_term' => $legacyOrKept($oldRow['utm_term'] ?? null, 'utm_term'),
            'utm_content' => $legacyOrKept($oldRow['utm_content'] ?? null, 'utm_content'),
            'utm_group' => $oldRow['utm_group'] ?? null,
            'utm_asset_group' => $oldRow['utm_asset_group'] ?? null,
            'site_source' => $oldRow['site_source'] ?? null,
            'form_name' => $oldRow['form_name'] ?? null,
            'form_position' => $oldRow['form_position'] ?? null,
            'device' => $oldRow['device'] ?? null,
            'ip_address' => $oldRow['ip_address'] ?? null,
            'user_fingerprint' => $oldRow['user_fingerprint'] ?? null,
            'client_cookie_id' => $oldRow['client_cookie_id'] ?? null,
            'gclid' => $legacyOrKept($oldRow['gclid'] ?? $oldRow['gdid'] ?? null, 'gclid'),
            'gbraid' => $legacyOrKept($oldRow['gbraid'] ?? null, 'gbraid'),
            'wbraid' => $legacyOrKept($oldRow['wbraid'] ?? null, 'wbraid'),
            'referrer' => $oldRow['referrer'] ?? null,
            'referral_1' => $oldRow['referral_1'] ?? null,
            'referral_2' => $oldRow['referral_2'] ?? null,
            'referral_3' => $oldRow['referral_3'] ?? null,
            'referral_4' => $oldRow['referral_4'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['lead_id'], [
            'utm_url', 'utm_source', 'utm_campaign', 'utm_medium', 'utm_term', 'utm_content',
            'utm_group', 'utm_asset_group', 'site_source', 'form_name', 'form_position',
            'device', 'ip_address', 'user_fingerprint', 'client_cookie_id',
            'gclid', 'gbraid', 'wbraid', 'referrer', 'referral_1', 'referral_2', 'referral_3', 'referral_4',
            'updated_at',
        ]);
    }
}
