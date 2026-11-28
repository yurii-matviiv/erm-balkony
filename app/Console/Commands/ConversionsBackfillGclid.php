<?php

namespace App\Console\Commands;

use App\Models\ConversionOutbox;
use App\Models\Lead;
use App\Models\LeadMarketingData;
use App\Services\Conversions\ClickIdResolver;
use Illuminate\Console\Command;

/**
 * One-off catch-up: conversions that were already sent WITHOUT a click id (hashed phone/email only)
 * but whose gclid can be found now (the lead got it later, another lead of the same client has it,
 * or Binotel call tracking has it). Each match puts its outbox row back into the queue with a "-g"
 * transaction id (one row per lead+kind is unique) (Google would drop a repeat of the old id) and goes through the normal
 * buffer -> dispatcher -> Google pipeline, i.e. it respects the mode (off/validate/live).
 *
 * Dry run by default: prints what would be queued. Nothing is written without --apply.
 */
class ConversionsBackfillGclid extends Command
{
    protected $signature = 'conversions:backfill-gclid {--apply : actually queue the rows (default: dry run)} {--days=90 : lookback, Google accepts clicks up to 90 days old} {--limit=0 : max rows to queue (0 = no limit)} {--no-binotel : do not query Binotel (fast: only the lead and the client other leads)}';

    protected $description = 'Re-queue already sent conversions that had no gclid, when a gclid can be found now (dry run by default)';

    public function handle(ClickIdResolver $resolver): int
    {
        $days = min((int) $this->option('days'), (int) config('conversions.lookback_days', 90));
        $apply = (bool) $this->option('apply');
        $limit = (int) $this->option('limit');

        $rows = ConversionOutbox::query()
            ->whereIn('status', [ConversionOutbox::STATUS_SENT, ConversionOutbox::STATUS_CONFIRMED])
            ->where(fn ($q) => $q->whereNull('click_id')->orWhere('click_id', ''))
            ->whereNull('resend_reason')
            ->where('event_time', '>=', now()->subDays($days))
            ->orderBy('id')
            ->get();

        $found = ['lead' => 0, 'client_lead' => 0, 'binotel' => 0];
        $queued = 0;
        $none = 0;

        foreach ($rows as $row) {
            if ($apply && $limit > 0 && $queued >= $limit) {
                break;
            }

            $newTx = $row->transaction_id.'-g';

            if (str_ends_with($row->transaction_id, '-g')) {
                continue; // already re-queued
            }

            $lead = Lead::with(['marketingData', 'client'])->find($row->lead_id);

            if (! $lead) {
                continue;
            }

            $gclid = null;
            $source = null;

            if (! empty($lead->marketingData?->gclid)) {
                [$gclid, $source] = [$lead->marketingData->gclid, ClickIdResolver::SRC_LEAD_LATE];
            } elseif ($row->kind === ConversionOutbox::KIND_SALE && ($other = $resolver->clientLeadWithGclid($lead, $row->event_time))) {
                [$gclid, $source] = [$other->marketingData->gclid, ClickIdResolver::SRC_CLIENT_LEAD];
            } elseif ($call = $this->binotel($resolver, $lead)) {
                if (! LeadMarketingData::where('gclid', $call['gclid'])->where('lead_id', '!=', $lead->id)->exists()) {
                    $gclid = $call['gclid'];
                    $source = ClickIdResolver::SRC_BINOTEL;

                    if ($apply) {
                        $data = LeadMarketingData::firstOrNew(['lead_id' => $lead->id]);
                        $data->gclid = $gclid;
                        $data->save();
                    }
                }
            }

            if ($gclid === null) {
                $none++;

                continue;
            }

            $found[$source === ClickIdResolver::SRC_LEAD_LATE ? 'lead' : $source]++;
            $this->line(sprintf('#%d lead %d %s -> %s (%s)', $row->id, $row->lead_id, $row->kind, substr($gclid, 0, 12).'…', $source));

            if ($apply && ($limit === 0 || $queued < $limit)) {
                // One outbox row per (lead, kind) is enforced by a unique index, so the existing row
                // is put back into the queue with the click id and a new transaction id.
                $row->update([
                    'transaction_id' => $newTx,
                    'click_id_type' => 'gclid',
                    'click_id' => $gclid,
                    'click_source' => $source,
                    'status' => ConversionOutbox::STATUS_PENDING,
                    'skip_reason' => null,
                    'send_after' => now(),
                    'attempts' => 0,
                    'last_error' => null,
                    'google_request_id' => null,
                    'validated_at' => null,
                    'sent_at' => null,
                    'confirmed_at' => null,
                    'gclid_note' => null,
                    'resend_reason' => 'gclid_backfill',
                    'resent_at' => now(),
                ]);
                $queued++;
            }
        }

        $this->info(sprintf(
            '%s: кандидатів %d; знайдено gclid — у заявці %d, в іншій заявці клієнта %d, у Binotel %d; без gclid %d; поставлено в чергу %d.',
            $apply ? 'ЗАСТОСОВАНО' : 'DRY RUN (нічого не записано, додайте --apply)',
            $rows->count(), $found['lead'], $found['client_lead'], $found['binotel'], $none, $queued,
        ));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function binotel(ClickIdResolver $resolver, Lead $lead): ?array
    {
        if ($this->option('no-binotel') || ! \App\Services\Conversions\ConversionSettings::binotelCheck()) {
            return null;
        }

        try {
            return $resolver->findInBinotel($lead);
        } catch (\Throwable $e) {
            $this->warn('Binotel: '.$e->getMessage());

            return null;
        }
    }
}
