<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportDispatcher;
use Illuminate\Console\Command;

/**
 * Розсилка звітів у Telegram за налаштуваннями сторінки «Звіти в Telegram». Планувальник щохвилини.
 * Лише на хостингу (telegram.reports_allowed), щоб локальна копія не дублювала звіти.
 */
class ReportsDispatch extends Command
{
    protected $signature = 'reports:dispatch {--force : запустити й не на хостингу}';

    protected $description = 'Telegram: розіслати звіти, чий час настав (сторінка «Звіти в Telegram»)';

    public function handle(ReportDispatcher $dispatcher): int
    {
        if (! $this->option('force') && ! config('telegram.reports_allowed')) {
            return self::SUCCESS;
        }

        $sent = $dispatcher->runDue();
        if ($sent > 0) {
            $this->info("Надіслано: {$sent}");
        }

        return self::SUCCESS;
    }
}
