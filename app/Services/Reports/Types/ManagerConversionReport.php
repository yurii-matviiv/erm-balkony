<?php

namespace App\Services\Reports\Types;

use App\Models\Lead;
use App\Models\TelegramReport;
use App\Models\User;
use App\Services\Reports\ReportType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Керівнику: конверсія менеджерів з цільових заявок — останні 15 днів проти попередніх 15 (динаміка).
 * Цільова заявка = не відсів (відсів: «Нецільовий», «Інше місто», «Скасовано») і вже оброблена (не висить у «Новий/Прийнято/Не відповідає»).
 * Конверсія = цільові заявки, за якими є замовлення, / цільові заявки. Заявки за період рахуються за датою створення (Київ).
 * Свіжі заявки ще дозрівають, тому конверсія останнього періоду занижена. docs/modules/telegram-reports.md
 */
class ManagerConversionReport implements ReportType
{
    private const DAYS = 15;

    public function label(): string
    {
        return 'Керівнику: конверсія менеджерів (15 днів проти попередніх 15)';
    }

    public function optionFields(): array
    {
        return [];
    }

    public function build(TelegramReport $report, CarbonImmutable $now, ?User $user = null): ?array
    {
        $tz = (string) config('conversions.timezone', 'Europe/Kyiv');
        $today = $now->setTimezone($tz)->startOfDay();
        $curFrom = $today->subDays(self::DAYS - 1);
        $prevFrom = $curFrom->subDays(self::DAYS);

        $cur = $this->stats($curFrom, $now);
        $prev = $this->stats($prevFrom, $curFrom);

        $ids = array_values(array_unique(array_merge(array_keys($cur), array_keys($prev))));
        if ($ids === []) {
            return null;
        }

        $names = User::whereIn('id', $ids)->where('is_active', true)->pluck('name', 'id')->map(fn ($n) => explode(' ', trim((string) $n))[0])->all();

        $rows = [];
        foreach (array_keys($names) as $id) {
            $rows[] = ['name' => $names[$id] ?? '#'.$id, 'cur' => $cur[$id] ?? [0, 0], 'prev' => $prev[$id] ?? [0, 0]];
        }
        usort($rows, fn ($a, $b) => $this->pct($b['cur']) <=> $this->pct($a['cur']));

        $sum = fn (string $k, int $i) => array_sum(array_map(fn ($r) => $r[$k][$i], $rows));
        $rows[] = ['name' => 'Разом', 'cur' => [$sum('cur', 0), $sum('cur', 1)], 'prev' => [$sum('prev', 0), $sum('prev', 1)]];

        $lines = [$this->pad('Менеджер', 11).$this->pad('Було', 16).$this->pad('Стало', 16).'Різниця'];
        foreach ($rows as $r) {
            $diff = $this->pct($r['cur']) - $this->pct($r['prev']);
            $lines[] = $this->pad(mb_substr($r['name'], 0, 10), 11)
                .$this->pad($this->cell($r['prev']), 16)
                .$this->pad($this->cell($r['cur']), 16)
                .($diff > 0 ? '+' : '').number_format($diff, 1, '.', '').' п.п.';
        }

        $fmt = fn (CarbonImmutable $d) => $d->format('d.m');
        $text = "<b>Конверсія менеджерів</b>\n"
            .'Було: '.$fmt($prevFrom).'–'.$fmt($curFrom->subDay()).' · Стало: '.$fmt($curFrom).'–'.$fmt($today)."\n\n"
            .'<pre>'.e(implode("\n", $lines))."</pre>\n"
            .'У клітинці: замовлення / цільові заявки і %. Заявки останніх днів ще дозрівають, тому «Стало» трохи занижене.';

        return ['text' => $text];
    }

    /** @return array<int, array{0:int,1:int}> менеджер => [замовлення, цільові заявки] */
    private function stats(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('leads as l')
            ->whereNotNull('l.manager_id')
            ->where('l.created_at', '>=', $from->utc())
            ->where('l.created_at', '<', $to->utc())
            // Відсів: lost з причиною «Нецільовий» / «Інше місто» / «Скасовано».
            ->whereNot(fn ($q) => $q->where('l.status', 'lost')->where(function ($r) {
                $r->where('l.lost_reason', 'like', 'Нецільовий%')
                    ->orWhere('l.lost_reason', 'like', 'Інше місто%')
                    ->orWhere('l.lost_reason', 'like', 'Скасовано%');
            }))
            // Ще не оброблені заявки не рахуємо: вони не цільові й не відсів.
            ->whereNot(fn ($q) => $q->where('l.status', 'open')->whereIn('l.stage', Lead::PRE_QUALIFIED_STAGES))
            ->selectRaw('l.manager_id, COUNT(*) as target, SUM(EXISTS(SELECT 1 FROM orders o WHERE o.lead_id = l.id AND o.total_price > 0)) as ordered')
            ->groupBy('l.manager_id')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->manager_id] = [(int) $r->ordered, (int) $r->target];
        }

        return $out;
    }

    /** Доповнення пробілами до ширини за символами (sprintf рахує байти й ламає кирилицю). */
    private function pad(string $text, int $width): string
    {
        return $text.str_repeat(' ', max(1, $width - mb_strlen($text)));
    }

    /** @param array{0:int,1:int} $v */
    private function pct(array $v): float
    {
        return $v[1] > 0 ? round($v[0] / $v[1] * 100, 1) : 0.0;
    }

    /** @param array{0:int,1:int} $v */
    private function cell(array $v): string
    {
        return $v[1] > 0 ? $v[0].'/'.$v[1].' '.number_format($this->pct($v), 1, '.', '').'%' : '—';
    }
}
