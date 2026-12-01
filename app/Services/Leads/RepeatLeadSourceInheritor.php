<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\LeadMarketingData;

/**
 * Повторне звернення клієнта: нова заявка бере рекламне джерело (gclid/gbraid/wbraid, UTM, ресурс)
 * з попередньої заявки цього ж клієнта за останні N днів (config conversions.lookback_days, 90),
 * щоб продаж у новій заявці не лишався «без джерела» і Google отримав клік.
 *
 * Правила (docs/modules/leads.md, «Повторна заявка»):
 *  - заявка НЕ зливається і НЕ дублюється: нова створюється завжди, `created_at` не змінюється;
 *  - беремо найсвіжішу попередню заявку з click id; якщо власні click id у заявки вже є — нічого не робимо;
 *  - відлік 90 днів — від дати першого кліку (`click_at`), а не від створення першої заявки, щоб
 *    ланцюжок повторних заявок не «продовжував» застарілий gclid;
 *  - пише лише в нову БД (lead_marketing_data); стару CRM не чіпає.
 */
class RepeatLeadSourceInheritor
{
    /** Поля джерела, що копіюються. Пристрій/IP/fingerprint/referrer належать конкретному візиту — не копіюємо. */
    private const COPY = [
        'gclid', 'gbraid', 'wbraid',
        'utm_url', 'utm_source', 'utm_campaign', 'utm_medium', 'utm_term', 'utm_content', 'utm_group', 'utm_asset_group',
        'site_source',
    ];

    /** @return Lead|null заявка-джерело, якщо успадкування відбулось */
    public function inherit(Lead $lead): ?Lead
    {
        if (! $lead->client_id) {
            return null;
        }

        $own = $lead->marketingData;

        if ($own && ($this->filled($own->gclid) || $this->filled($own->gbraid) || $this->filled($own->wbraid))) {
            return null;
        }

        $createdAt = $lead->created_at ?? now();
        $from = $createdAt->copy()->subDays((int) config('conversions.lookback_days', 90));

        $source = Lead::query()
            ->where('client_id', $lead->client_id)
            ->where('id', '!=', $lead->id)
            ->where('created_at', '<=', $createdAt)
            ->where('created_at', '>=', $from)
            ->whereHas('marketingData', function ($q) use ($from): void {
                $q->where(fn ($w) => $w->where('gclid', '!=', '')->orWhere('gbraid', '!=', '')->orWhere('wbraid', '!=', ''))
                    ->where(fn ($w) => $w->whereNull('click_at')->orWhere('click_at', '>=', $from));
            })
            ->with('marketingData')
            ->orderByDesc('created_at')
            ->first();

        if (! $source) {
            return null;
        }

        $m = $source->marketingData;
        $values = [];

        foreach (self::COPY as $column) {
            $values[$column] = $m->{$column};
        }

        $values['inherited_from_lead_id'] = $source->id;
        $values['click_at'] = $m->click_at ?? $source->created_at;

        LeadMarketingData::updateOrCreate(['lead_id' => $lead->id], $values);
        $lead->unsetRelation('marketingData');

        return $source;
    }

    /** Відкрита свіжа заявка цього клієнта (для підказки менеджеру «продовжити в ній?»). */
    public function openRecentLead(Lead $lead): ?Lead
    {
        if (! $lead->client_id) {
            return null;
        }

        return Lead::query()
            ->where('client_id', $lead->client_id)
            ->where('id', '!=', $lead->id)
            ->where('status', 'open')
            ->where('created_at', '>=', now()->subDays((int) config('conversions.repeat_lead.open_notice_days', 30)))
            ->orderByDesc('created_at')
            ->first();
    }

    private function filled(?string $value): bool
    {
        return trim((string) $value) !== '';
    }
}
