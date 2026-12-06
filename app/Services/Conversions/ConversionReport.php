<?php

namespace App\Services\Conversions;

use App\Models\ConversionOutbox;
use App\Models\Lead;
use Carbon\CarbonImmutable;

/**
 * Зведення по конверсіях Google Ads за один день (за Києвом) для Telegram: скільки відправлено,
 * скільки Google прийняв, скільки з gclid і без, що в черзі, чи є проблеми. Лише читає conversion_outbox.
 */
class ConversionReport
{
    /**
     * @return array<string, mixed>
     */
    public function forDay(CarbonImmutable $dayKyiv, string $mode): array
    {
        $tz = (string) config('conversions.timezone', 'Europe/Kyiv');
        $from = $dayKyiv->setTimezone($tz)->startOfDay()->utc();
        $to = $from->addDay();

        // У режимі перевірки нічого не йде в Google: рахуємо те, що пройшло validateOnly.
        $live = $mode === 'live';
        $column = $live ? 'sent_at' : 'validated_at';

        $rows = ConversionOutbox::query()
            ->where($column, '>=', $from)->where($column, '<', $to)
            ->get(['kind', 'status', 'click_id_type', 'click_id', 'click_source']);

        $hasGclid = fn (ConversionOutbox $r): bool => $r->click_id_type === 'gclid' && filled($r->click_id);
        $accepted = $live ? ConversionOutbox::STATUS_CONFIRMED : ConversionOutbox::STATUS_VALIDATED;
        $inProgress = $live ? ConversionOutbox::STATUS_SENT : null;

        $cancelled = ConversionOutbox::query()
            ->where('status', ConversionOutbox::STATUS_CANCELLED)
            ->where('updated_at', '>=', $from)->where('updated_at', '<', $to)
            ->count();

        $pending = ConversionOutbox::query()->where('status', ConversionOutbox::STATUS_PENDING);
        $waitingGclid = (clone $pending)->where('gclid_deadline_at', '>', now())->count();

        $failedOpen = ConversionOutbox::query()
            ->where('status', ConversionOutbox::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(7))
            ->orderByDesc('updated_at')
            ->get(['lead_id', 'kind', 'last_error']);

        // Заявки, за якими конверсію НЕ відправлено, бо етап ще «Новий» (Lead::PRE_QUALIFIED_STAGES): за 7 днів.
        // «Не прийняті» = без менеджера (як бейдж у старій CRM); «прийняті» = менеджер є, а статус не змінено.
        $hanging = Lead::query()
            ->where('status', 'open')
            ->whereIn('stage', Lead::PRE_QUALIFIED_STAGES)
            ->where('created_at', '>=', now()->subDays(7));
        $unaccepted = (clone $hanging)->whereNull('manager_id')->orderBy('id')->pluck('id');
        $acceptedNew = (clone $hanging)->whereNotNull('manager_id')->count();

        $stuck = $live ? ConversionOutbox::query()
            ->where('status', ConversionOutbox::STATUS_SENT)
            ->where('sent_at', '<', now()->subHours(3))
            ->count() : 0;

        return [
            'date' => $from->setTimezone($tz),
            'mode' => $mode,
            'total' => $rows->count(),
            'qualified' => $rows->where('kind', ConversionOutbox::KIND_QUALIFIED)->count(),
            'sale' => $rows->where('kind', ConversionOutbox::KIND_SALE)->count(),
            'accepted' => $rows->where('status', $accepted)->count(),
            'in_progress' => $inProgress ? $rows->where('status', $inProgress)->count() : 0,
            'failed' => $rows->where('status', ConversionOutbox::STATUS_FAILED)->count(),
            // Уже відправлені, але знову в черзі: змінилася сума продажу, піде повторно в найближчому вікні.
            'resend' => $rows->where('status', ConversionOutbox::STATUS_PENDING)->count(),
            'with_gclid' => $rows->filter($hasGclid)->count(),
            'without_gclid' => $rows->reject($hasGclid)->count(),
            'gclid_found' => $rows->filter($hasGclid)
                ->whereIn('click_source', [ClickIdResolver::SRC_BINOTEL, ClickIdResolver::SRC_CLIENT_LEAD])->count(),
            'cancelled' => $cancelled,
            'pending' => (clone $pending)->count(),
            'waiting_gclid' => $waitingGclid,
            'failed_open' => $failedOpen->count(),
            'failed_examples' => $failedOpen->take(3)->map(fn ($r) => [
                'lead_id' => $r->lead_id,
                'kind' => $r->kind,
                'error' => mb_substr((string) $r->last_error, 0, 140),
            ])->all(),
            'stuck' => $stuck,
            'unaccepted_ids' => $unaccepted->all(),
            'accepted_new' => $acceptedNew,
        ];
    }

    /**
     * Текст для Telegram (HTML: лише теги b, i, code).
     *
     * @param  array<string, mixed>  $d
     */
    public function message(array $d): string
    {
        $live = $d['mode'] === 'live';
        $problems = [];

        if ($d['failed_open'] > 0) {
            $problems[] = "відхилено або з помилкою: {$d['failed_open']} (за 7 днів)";
        }

        if ($d['stuck'] > 0) {
            $problems[] = "Google не підтвердив понад 3 години: {$d['stuck']}";
        }

        $lines = [];
        $lines[] = '📊 <b>Конверсії Google Ads — '.$d['date']->format('d.m.Y').'</b>'
            .(! empty($d['partial']) ? ' (проміжний, день ще триває)' : '');
        $lines[] = $problems === [] ? '✅ Проблем немає' : '⚠️ <b>Потрібна увага:</b> '.implode('; ', $problems);

        if (! $live) {
            $lines[] = '<i>Режим «'.($d['mode'] === 'validate' ? 'перевірка' : 'вимкнено').'»: у Google нічого не йде, нижче лише перевірені.</i>';
        }

        $lines[] = '';

        if ($d['total'] === 0) {
            $lines[] = ($live ? 'Відправлено' : 'Перевірено').': 0. Цього дня конверсій не було.';
        } else {
            $lines[] = ($live ? 'Відправлено' : 'Перевірено').": <b>{$d['total']}</b> (кваліфікація {$d['qualified']}, продаж {$d['sale']})";
            $lines[] = ($live ? 'Google прийняв' : 'Пройшли перевірку').": <b>{$d['accepted']}</b>"
                .($d['in_progress'] > 0 ? ", ще обробляється {$d['in_progress']}" : '')
                .($d['resend'] > 0 ? ", чекає на повторну відправку (змінилась сума) {$d['resend']}" : '')
                .($d['failed'] > 0 ? ", відхилив {$d['failed']}" : '');
            $pct = (int) round($d['with_gclid'] / $d['total'] * 100);
            $lines[] = '';
            $lines[] = "З gclid: <b>{$d['with_gclid']}</b> ({$pct}%)".($d['gclid_found'] > 0 ? ", із них знайдено під час звірки {$d['gclid_found']}" : '');
            $lines[] = "Без gclid (лише телефон/email): <b>{$d['without_gclid']}</b>";
        }

        $lines[] = '';
        $lines[] = "Скасовано до відправки (заявка стала нецільовою чи виправлена): {$d['cancelled']}";
        $lines[] = "У черзі на наступні вікна: {$d['pending']}".($d['waiting_gclid'] > 0 ? ", із них чекають на gclid {$d['waiting_gclid']}" : '');

        $unaccepted = count($d['unaccepted_ids']);
        $lines[] = '';
        $lines[] = 'Заявки у статусі «Новий» (за 7 днів), конверсію ще не відправлено: <b>'.($unaccepted + $d['accepted_new']).'</b>';
        $lines[] = "• не прийняті менеджером: <b>{$unaccepted}</b>".($unaccepted > 0 ? ' (#'.implode(', #', array_slice($d['unaccepted_ids'], 0, 8)).')' : '');
        $lines[] = "• прийняті, але статус не змінено: <b>{$d['accepted_new']}</b>";

        foreach ($d['failed_examples'] as $ex) {
            $lines[] = '• заявка #'.$ex['lead_id'].': <code>'.e($ex['error']).'</code>';
        }

        return implode("\n", $lines);
    }
}
