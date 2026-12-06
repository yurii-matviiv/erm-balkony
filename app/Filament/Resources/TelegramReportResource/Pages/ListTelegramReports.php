<?php

namespace App\Filament\Resources\TelegramReportResource\Pages;

use App\Filament\Resources\TelegramReportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTelegramReports extends ListRecords
{
    protected static string $resource = TelegramReportResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
