<?php

namespace App\Console\Commands;

use App\Models\MonobankAccount;
use App\Services\Monobank\MonobankSync;
use Illuminate\Console\Command;

class SyncMonobank extends Command
{
    protected $signature = 'monobank:sync';

    protected $description = 'Завантажити залишки й операції Monobank (лише читання з банку)';

    public function handle(MonobankSync $sync): int
    {
        MonobankAccount::query()->where('is_active', true)->whereNotNull('token')->get()
            ->each(fn (MonobankAccount $account) => $sync->sync($account));

        return self::SUCCESS;
    }
}
