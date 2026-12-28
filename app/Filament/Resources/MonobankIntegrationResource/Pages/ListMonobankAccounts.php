<?php

namespace App\Filament\Resources\MonobankIntegrationResource\Pages;

use App\Filament\Concerns\HasInstructionModal;
use App\Filament\Resources\MonobankIntegrationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

class ListMonobankAccounts extends ListRecords
{
    use HasInstructionModal;

    protected static string $resource = MonobankIntegrationResource::class;

    public function getHeading(): string|Htmlable
    {
        return new HtmlString(e(parent::getHeading()).$this->instructionLink('instruction'));
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->instructionAction('instruction', 'Monobank — як підключити', 'filament.pages.monobank-instruction')
                ->extraAttributes(['class' => 'hidden']),
            CreateAction::make()
                ->label('Додати акаунт')
                ->modalHeading('Новий акаунт Monobank')
                ->visible(fn (): bool => MonobankIntegrationResource::canManage()),
        ];
    }
}
