<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Support\Enums\Width;

/**
 * Standard "Інструкція" button for a page block: a full-screen modal with the
 * block's rules (see docs/INSTRUCTIONS.md for the convention and the text structure).
 *
 * In the page class:
 *
 *     use HasInstructionModal;
 *
 *     public function fooInstructionAction(): Action
 *     {
 *         return $this->instructionAction('fooInstruction', 'Назва блоку — як це працює', 'filament.pages.foo-instruction', [...]);
 *     }
 *
 * In the block's blade (section header slot):
 *
 *     <x-slot name="afterHeader">{{ $this->fooInstructionAction }}</x-slot>
 *
 * Action name must equal the method name without the "Action" suffix.
 *
 * СТАНДАРТ МІСЦЯ (docs/INSTRUCTIONS.md): інструкція ЦІЛОЇ СТОРІНКИ стоїть одразу після назви сторінки і виглядає як легке
 * посилання (іконка + слово «Інструкція»), а не кнопка. Для цього:
 *   1) дія реєструється в getHeaderActions() з ->extraAttributes(['class' => 'hidden']) (її відкриває посилання, не кнопка);
 *   2) посилання додається до назви: instructionLink('імʼя дії') у getHeading() сторінки (або в шапці власного getHeader()).
 * Інструкція окремого БЛОКА лишається в шапці блока, у тому самому легкому вигляді (instructionAction() тепер повертає посилання).
 */
trait HasInstructionModal
{
    /** @param array<string,mixed> $data variables for the instruction view */
    protected function instructionAction(string $name, string $heading, string $view, array $data = []): Action
    {
        return Action::make($name)
            ->label('Інструкція')
            ->icon('heroicon-o-question-mark-circle')
            ->color('gray')
            ->link()
            ->size('sm')
            ->modalHeading($heading)
            ->modalWidth(Width::Screen)
            ->modalContent(fn () => view($view, $data))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Закрити');
    }

    /**
     * Легке посилання «Інструкція» для шапки сторінки: іконка + слово, без рамки й заливки. Відкриває дію з іменем $actionName
     * (дія має бути на сторінці; див. стандарт у docblock трейта).
     */
    public function instructionLink(string $actionName): \Illuminate\Support\HtmlString
    {
        $name = e($actionName);

        return new \Illuminate\Support\HtmlString(
            '<a href="#" wire:click.prevent="mountAction(\''.$name.'\')" title="Інструкція до цієї сторінки" '
            .'style="display:inline-flex;align-items:center;gap:.3rem;margin-left:1rem;font-size:.9rem;font-weight:400;color:#6b7280;'
            .'text-decoration:none;vertical-align:middle;white-space:nowrap;" '
            .'onmouseover="this.style.textDecoration=\'underline\'" onmouseout="this.style.textDecoration=\'none\'">'
            .'<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" width="18" height="18" aria-hidden="true">'
            .'<path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" /></svg>'
            .'Інструкція</a>'
        );
    }
}
