<?php

namespace App\Services\Conversions;

use App\Models\ConversionOutbox;
use App\Models\Lead;
use App\Support\CrmLinks;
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

        $oldest = now()->subDays((int) config('telegram.reports_max_days', 90));
        $pending = ConversionOutbox::query()->where('status', ConversionOutbox::STATUS_PENDING)->where('created_at', '>=', $oldest);
        $waitingGclid = (clone $pending)->where('gclid_deadline_at', '>', now())->count();

        $failedOpen = ConversionOutbox::query()
            ->where('status', ConversionOutbox::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(7))
            ->orderByDesc('updated_at')
            ->get(['lead_id', 'kind', 'last_error']);

        // Заявки, за якими конверсію НЕ відправлено, бо етап ще «Новий» (Lead::PRE_QUALIFIED_STAGES): за N днів (ковзне вікно від «зараз»).
        // «Не прийняті» = без менеджера (як бейдж у старій CRM); «прийняті» = менеджер є, а статус не змінено.
        $newDays = (int) config('conversions.report.new_days', 10);
        $hanging = Lead::query()
            ->where('status', 'open')
            ->whereIn('stage', Lead::PRE_QUALIFIED_STAGES)
            ->where('created_at', '>=', now()->subDays($newDays));
        $unaccepted = (clone $hanging)->whereNull('manager_id')->orderBy('id')->pluck('id');
        $acceptedNew = (clone $hanging)->whereNotNull('manager_id')->orderBy('created_at')->with('manager:id,name,last_name,is_active')->get(['id', 'legacy_id', 'created_at', 'manager_id']);
        // «Прийняті, але статус не змінено» по менеджерах: прізвище => кількість (більше зверху).
        $acceptedByManager = $acceptedNew->groupBy(fn (Lead $l) => $this->surname($l->manager))->map->count()->sortDesc()->all();

        $stuck = $live ? ConversionOutbox::query()
            ->where('status', ConversionOutbox::STATUS_SENT)
            ->where('sent_at', '<', now()->subHours(3))
            ->where('sent_at', '>=', $oldest)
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
            'accepted_new' => $acceptedNew->count(),
            'accepted_by_manager' => $acceptedByManager,
            'accepted_new_leads' => $acceptedNew->map(fn (Lead $l) => ['id' => $l->id, 'legacy_id' => $l->legacy_id ?? $l->id, 'date' => $l->created_at?->format('d.m')])->all(),
            'new_days' => $newDays,
        ];
    }

    /**
     * Текст для Telegram (HTML: лише теги b, i, code). Дві частини: техніка (відправка в Google) і менеджери
     * (заявки, що висять у «Новий», тож конверсія не йде).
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

        if (! $live) {
            $lines[] = '<i>Режим «'.($d['mode'] === 'validate' ? 'перевірка' : 'вимкнено').'»: у Google нічого не йде, нижче лише перевірені.</i>';
        }

        // Спершу необроблені заявки («Новий»): для власника це найважливіше, тому вище за техніку.
        $unaccepted = count($d['unaccepted_ids']);
        $hanging = $unaccepted + $d['accepted_new'];
        $days = $d['new_days'] ?? 10;
        $lines[] = '';

        if ($hanging === 0) {
            $lines[] = "✅ Усі заявки за {$days} днів оброблені, статус «Новий» не висить.";
        } else {
            $lines[] = "🚨 <b>Увага! {$hanging} ".$this->notProcessed($hanging).'</b>';
            $lines[] = '<b>Через це не відправлено в Google!</b>';
            $lines[] = '';
            $lines[] = 'Поки статус «Новий», Google не знає про цих клієнтів, а реклама навчається гірше. Це не збій системи, а необроблені заявки.';
            $lines[] = '';
            $lines[] = "<b>Заявки в статусі «Новий», {$hanging} шт.:</b>";
            $lines[] = '';
            $lines[] = "🔴 Ніхто не взяв у роботу: <b>{$unaccepted}</b>";
            if ($unaccepted > 0) {
                $lines[] = '#'.implode(', #', array_slice($d['unaccepted_ids'], 0, 10)).($unaccepted > 10 ? ' …' : '');
            }
            $lines[] = '';

            $byManager = [];
            foreach (($d['accepted_by_manager'] ?? []) as $name => $count) {
                $byManager[] = e((string) $name).' '.$count;
            }
            $lines[] = "🟠 Взяті, але статус не змінений: <b>{$d['accepted_new']}</b>";
            if ($byManager !== []) {
                $lines[] = implode(', ', $byManager);
            }
            $lines[] = '';
            $lines[] = 'Менеджери повинні змінити статуси в кожній заявці.';
            if ($d['accepted_new'] > 0) {
                $lines[] = 'Кнопки нижче відкривають заявку в ERM 👇';
            }
        }

        $lines[] = '';
        $lines[] = '⚙️ <b>Відправка в Google</b>';
        $lines[] = $problems === [] ? '✅ Технічних проблем немає' : '🛑 <b>Технічна проблема:</b> '.implode('; ', $problems);

        if ($d['total'] === 0) {
            $lines[] = ($live ? 'Відправлено' : 'Перевірено').': <b>0</b>. Цього дня конверсій не було.';
        } else {
            $lines[] = ($live ? 'Відправлено' : 'Перевірено').": <b>{$d['total']}</b> (кваліфікація {$d['qualified']}, продаж {$d['sale']})";
            $lines[] = ($live ? 'Google прийняв' : 'Пройшли перевірку').": <b>{$d['accepted']}</b>"
                .($d['in_progress'] > 0 ? ", ще обробляється {$d['in_progress']}" : '')
                .($d['resend'] > 0 ? ", чекає на повторну відправку (змінилась сума) {$d['resend']}" : '')
                .($d['failed'] > 0 ? ", відхилив {$d['failed']}" : '');
            $pct = (int) round($d['with_gclid'] / $d['total'] * 100);
            $lines[] = "З gclid: <b>{$d['with_gclid']}</b> ({$pct}%)".($d['gclid_found'] > 0 ? ", із них знайдено під час звірки {$d['gclid_found']}" : '');
            $lines[] = "Без gclid (лише телефон/email): <b>{$d['without_gclid']}</b>";
        }

        $lines[] = "Скасовано до відправки (заявка стала нецільовою чи виправлена): {$d['cancelled']}";
        $lines[] = "У черзі на наступні вікна: {$d['pending']}".($d['waiting_gclid'] > 0 ? ", із них чекають на gclid {$d['waiting_gclid']}" : '');

        foreach ($d['failed_examples'] as $ex) {
            $lines[] = '• заявка #'.$ex['lead_id'].': <code>'.e($ex['error']).'</code>';
        }

        return implode("\n", $lines);
    }

    /** «заявка не оброблена» / «заявки не оброблено» / «заявок не оброблено» за числом. */
    private function notProcessed(int $n): string
    {
        $last = $n % 10;
        $tail = $n % 100;
        if ($last === 1 && $tail !== 11) {
            return 'заявка не оброблена';
        }

        return ($last >= 2 && $last <= 4 && ($tail < 12 || $tail > 14)) ? 'заявки не оброблено' : 'заявок не оброблено';
    }

    /** Прізвище менеджера для повідомлення (в БД прізвище або окремо, або першим словом у name). */
    private function surname(?\App\Models\User $user): string
    {
        if (! $user?->is_active) {
            return 'без менеджера';
        }
        $last = trim((string) $user->last_name);
        if ($last !== '') {
            return $last;
        }
        $first = preg_split('/\s+/u', trim((string) $user->name), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';

        return $first !== '' ? $first : 'без імені';
    }

    /**
     * Кнопки-посилання на заявки «прийняті, але статус не змінено» (дата · номер), по дві в рядку.
     *
     * @param  array<string, mixed>  $d
     * @return array<int, array<int, array{text: string, url: string}>>
     */
    public function keyboard(array $d): array
    {
        $max = (int) config('conversions.report.max_buttons', 30);

        $buttons = array_map(fn (array $l) => [
            'text' => "{$l['date']} · #{$l['id']}",
            'url' => CrmLinks::lead((int) ($l['legacy_id'] ?? $l['id'])),
        ], array_slice($d['accepted_new_leads'] ?? [], 0, $max));

        return array_chunk($buttons, 2);
    }
}
