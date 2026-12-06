<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Reports\WelcomeMessage;
use Illuminate\Console\Command;

/**
 * Перевірка повідомлення після підключення до АІ-помічника «очима» працівника: php artisan reports:welcome 29 --to=1 --all
 */
class ReportsWelcome extends Command
{
    protected $signature = 'reports:welcome {user : id працівника} {--to= : кому надіслати (за замовчуванням йому)} {--all : враховувати й вимкнені звіти}';

    protected $description = 'Telegram: надіслати «що ви отримуватимете» і перші звіти, як після підключення';

    public function handle(WelcomeMessage $welcome): int
    {
        $user = User::findOrFail($this->argument('user'));
        $to = $this->option('to') ? User::findOrFail($this->option('to')) : null;
        $reports = $welcome->reportsFor($user, (bool) $this->option('all'));

        $this->line($welcome->text($reports) ?? 'Звітів для цього працівника немає: надіслано б лише вітання.');
        $welcome->send($user, $to, (bool) $this->option('all'));

        return self::SUCCESS;
    }
}
