<?php

namespace App\Console\Commands;

use App\Services\Binotel\MissedCallsSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Підтягує дзвінки Binotel у binotel_calls і перераховує список «Не прийняті» (binotel_missed_numbers). docs/modules/missed-calls.md */
class SyncMissedCalls extends Command
{
    protected $signature = 'calls:missed-sync {--days=2 : за скільки останніх днів завантажити (щодоби 30)}';

    protected $description = 'Дзвінки Binotel → binotel_calls і список номерів без розмови binotel_missed_numbers (лише читання з Binotel)';

    public function handle(MissedCallsSync $sync): int
    {
        $days = max(1, min(62, (int) $this->option('days')));
        $now = CarbonImmutable::now();

        try {
            $r = $sync->run($now->subDays($days), $now);
        } catch (\Throwable $e) {
            $this->error('Помилка: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Дзвінків: {$r['calls']}, номерів: {$r['numbers']}, у списку «Не прийняті»: {$r['listed']} (за {$days} дн.)");

        return self::SUCCESS;
    }
}
