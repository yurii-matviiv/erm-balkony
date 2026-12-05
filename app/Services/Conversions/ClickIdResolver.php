<?php

namespace App\Services\Conversions;

use App\Models\ConversionOutbox;
use App\Models\Lead;
use App\Models\LeadMarketingData;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Decides, right before a conversion is sent, where its gclid comes from.
 * Order (see docs/modules/integrations.md, "Звірка gclid перед відправкою"):
 *
 *  1. the lead already has a gclid                         -> send now
 *  2. sale only: another lead of the same client has one   -> send now (click_source = client_lead)
 *  3. Binotel call tracking has it for this client's call  -> write into the lead, send now
 *  4. not found: a qualified lead from a call waits, re-checking Binotel every
 *     `recheck_minutes` (or in every send window), until 23:00 Kyiv time / the last window of the day; then it is sent anyway
 *     (hashed phone/email only). Sales and other sources are sent without waiting.
 *
 * Writes only to the NEW database (the lead's marketing data and the outbox row);
 * the old CRM is never touched.
 */
class ClickIdResolver
{
    public const SRC_LEAD = 'lead';

    public const SRC_LEAD_LATE = 'lead_late';

    public const SRC_CLIENT_LEAD = 'client_lead';

    public const SRC_BINOTEL = 'binotel';

    public const SRC_HASH_ONLY = 'hash_only';

    public function __construct(
        private ConversionPlanner $planner,
        private CallTrackingClient $callTracking,
    ) {}

    /**
     * @return array{send: bool, fields: array<string, mixed>}  fields = outbox columns to update
     */
    public function resolve(ConversionOutbox $row, Lead $lead, bool $binotelEnabled, ?CarbonInterface $now = null): array
    {
        $now ??= now();

        $click = $this->planner->clickId($lead);

        if ($click !== null && $click['type'] === 'gclid') {
            $inheritedFrom = $lead->marketingData?->inherited_from_lead_id;

            return $this->send($row, self::SRC_LEAD, $click['id'], null, null, $inheritedFrom ? 'повторна заявка, gclid із заявки #'.$inheritedFrom : null);
        }

        if ($row->kind === ConversionOutbox::KIND_SALE) {
            $other = $this->clientLeadWithGclid($lead, $row->event_time ?? $now);

            if ($other !== null) {
                return $this->send($row, self::SRC_CLIENT_LEAD, $other->marketingData->gclid, $now, 'gclid із заявки #'.$other->id.' цього клієнта');
            }
        }

        $note = null;

        if ($binotelEnabled) {
            try {
                $call = $this->findInBinotel($lead);
            } catch (\Throwable $e) {
                $call = null;
                $note = mb_substr('Binotel недоступний: '.$e->getMessage(), 0, 250);
            }

            if ($call !== null) {
                if ($this->gclidUsedByOtherLead($call['gclid'], $lead->id)) {
                    $note = 'gclid із Binotel уже є в іншій заявці — не використано';
                } else {
                    $this->storeInLead($lead, $call);

                    return $this->send($row, self::SRC_BINOTEL, $call['gclid'], $now, 'gclid із дзвінка Binotel '.$call['started_at']->format('d.m H:i'));
                }
            } elseif ($note === null) {
                $note = 'У Binotel gclid для цього клієнта не знайдено';
            }
        }

        $deadline = $row->gclid_deadline_at ?? ConversionSettings::gclidDeadline($now, $row->send_after);

        if ($binotelEnabled && $this->shouldWait($row, $lead) && $now->lt($deadline)) {
            // З вікнами відправки наступна звірка — у наступному вікні, без них — через `recheck_minutes`.
            $next = ConversionSettings::sendWindows() !== []
                ? ConversionSettings::nextSendTime($now)
                : $now->copy()->addMinutes((int) config('conversions.gclid_check.recheck_minutes', 60));

            return ['send' => false, 'fields' => [
                'gclid_checked_at' => $now,
                'gclid_check_attempts' => (int) $row->gclid_check_attempts + 1,
                'gclid_deadline_at' => $deadline,
                'gclid_note' => 'Чекаємо на gclid до '.Carbon::instance($deadline)->setTimezone(config('conversions.timezone', 'Europe/Kyiv'))->format('d.m H:i').'. '.$note,
                'send_after' => $next->gt($deadline) ? $deadline : $next,
            ]];
        }

        return ['send' => true, 'fields' => array_filter([
            'click_source' => self::SRC_HASH_ONLY,
            'gclid_checked_at' => $binotelEnabled ? $now : null,
            'gclid_check_attempts' => $binotelEnabled ? (int) $row->gclid_check_attempts + 1 : null,
        ], fn ($v) => $v !== null) + ['gclid_note' => $note ?? ($binotelEnabled ? null : 'Звірку з Binotel вимкнено')]];
    }

    /**
     * Only qualified leads that came from a call wait for a late gclid: Binotel call
     * tracking is the only place where it can still appear, and only a call has a call
     * tracking record. Sales never wait (a gclid never showed up later for a sale).
     */
    public function shouldWait(ConversionOutbox $row, Lead $lead): bool
    {
        return $row->kind === ConversionOutbox::KIND_QUALIFIED
            && in_array($lead->source, (array) config('conversions.gclid_check.wait_sources', ['call']), true);
    }

    /**
     * Another lead of the same client with a gclid, created before the event and not
     * older than the click lookback (Google rejects a click older than 90 days).
     */
    public function clientLeadWithGclid(Lead $lead, CarbonInterface $before): ?Lead
    {
        if (! $lead->client_id) {
            return null;
        }

        return Lead::query()
            ->where('client_id', $lead->client_id)
            ->where('id', '!=', $lead->id)
            ->where('created_at', '<=', $before)
            ->where('created_at', '>=', now()->subDays((int) config('conversions.lookback_days', 90)))
            ->whereHas('marketingData', fn ($q) => $q->whereNotNull('gclid')->where('gclid', '!=', ''))
            ->with('marketingData')
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @return array<string, mixed>|null the matching Binotel call with a gclid
     */
    public function findInBinotel(Lead $lead): ?array
    {
        $lead->loadMissing('client');
        $client = $lead->client;

        $keys = CallTrackingMatcher::phoneKeys($client ? [$client->phone, $client->phone2, $client->viber] : []);

        if ($keys === [] || $lead->created_at === null) {
            return null;
        }

        $daysBefore = (int) config('conversions.gclid_check.days_before', 3);
        $hoursAfter = (int) config('conversions.gclid_check.hours_after', 48);

        $calls = $this->callTracking->calls(
            $lead->created_at->copy()->subDays($daysBefore),
            min($lead->created_at->copy()->addHours($hoursAfter), now()),
        );

        return CallTrackingMatcher::pick($calls, $keys, $lead->created_at, $daysBefore, $hoursAfter);
    }

    private function gclidUsedByOtherLead(string $gclid, int $leadId): bool
    {
        return LeadMarketingData::query()->where('gclid', $gclid)->where('lead_id', '!=', $leadId)->exists();
    }

    /**
     * @param  array<string, mixed>  $call
     */
    private function storeInLead(Lead $lead, array $call): void
    {
        $data = LeadMarketingData::firstOrNew(['lead_id' => $lead->id]);
        $data->gclid = $call['gclid'];

        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $field) {
            if (empty($data->{$field}) && ! empty($call[$field])) {
                $data->{$field} = $call[$field];
            }
        }

        if (empty($data->utm_url) && ! empty($call['url'])) {
            $data->utm_url = $call['url'];
        }

        $data->save();
        $lead->unsetRelation('marketingData');
    }

    /**
     * @return array{send: bool, fields: array<string, mixed>}
     */
    private function send(ConversionOutbox $row, string $source, string $gclid, ?CarbonInterface $checkedAt, ?string $note, ?string $leadNote = null): array
    {
        return ['send' => true, 'fields' => array_filter([
            'click_id_type' => 'gclid',
            'click_id' => $gclid,
            'click_source' => $source,
            'gclid_checked_at' => $checkedAt,
            'gclid_check_attempts' => $checkedAt !== null ? (int) $row->gclid_check_attempts + 1 : null,
        ], fn ($v) => $v !== null) + ['gclid_note' => $note ?? $leadNote]];
    }
}
