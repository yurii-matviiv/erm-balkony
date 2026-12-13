<?php

namespace App\Filament\Resources\SupplierResource\Pages;

use App\Filament\Resources\SupplierResource;
use App\Models\Supplier;
use App\Services\Sync\LegacySupplierBridge;
use App\Support\Phone;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Validator;

/**
 * Картка постачальника (замість модального вікна): усі поля показані як звичайний
 * текст з іконками, а по кліку на значення воно стає полем вводу прямо на місці.
 * Зберігається одразу, як тільки закінчили вводити (див. components/inline-edit.blade.php).
 *
 * Контакти й платіжні профілі — блоки на цій же сторінці; додати/видалити — через
 * стандартні дії Filament (з підтвердженням для видалення).
 */
class ViewSupplier extends ViewRecord
{
    protected static string $resource = SupplierResource::class;

    public function getTitle(): string|\Illuminate\Contracts\Support\Htmlable
    {
        return 'Картка постачальника';
    }

    /** Правила перевірки кожного поля: модель на сторінці => поле => правила. */
    private function rules(): array
    {
        return [
            'supplier' => [
                'name' => ['required', 'string', 'max:255'],
                'notes' => ['nullable', 'string', 'max:5000'],
                'website' => ['nullable', 'url', 'max:500'],
                'request_form_url' => ['nullable', 'url', 'max:500'],
            ],
            'contact' => [
                'name' => ['required', 'string', 'max:255'],
                'position' => ['nullable', 'string', 'max:255'],
                'phone' => ['nullable', 'string', 'max:30', self::PHONE_RULE],
                'phone2' => ['nullable', 'string', 'max:30', self::PHONE_RULE],
                'email' => ['nullable', 'email', 'max:255'],
                'viber' => ['nullable', 'string', 'max:30', self::PHONE_RULE],
                'telegram' => ['nullable', 'string', 'max:50'],
                'comment' => ['nullable', 'string', 'max:5000'],
            ],
            'profile' => [
                'payer_name' => ['required', 'string', 'max:255'],
                'tax_id' => ['nullable', 'string', 'max:50'],
                'bank_name' => ['nullable', 'string', 'max:255'],
                'iban' => ['nullable', 'string', 'max:34'],
                'mfo' => ['nullable', 'string', 'max:10'],
                'comment' => ['nullable', 'string', 'max:5000'],
            ],
        ];
    }

    /** Єдина маска телефону (App\Support\Phone): +38 (0XX) XXX-XX-XX. */
    private const PHONE_RULE = 'regex:'.Phone::INPUT_REGEX;

    /** Поля, у яких лежить телефон: у базу йдуть як 380XXXXXXXXX, на екрані — у масці. */
    private const PHONE_FIELDS = ['phone', 'phone2', 'viber', 'telegram'];

    private const LABELS = [
        'name' => 'Назва / Ім\'я', 'notes' => 'Нотатки', 'website' => 'Сайт', 'request_form_url' => 'Форма запиту', 'position' => 'Посада', 'phone' => 'Телефон',
        'email' => 'Електронна пошта', 'phone2' => 'Додатковий телефон', 'viber' => 'Viber', 'telegram' => 'Telegram', 'comment' => 'Коментар', 'payer_name' => 'Платник',
        'tax_id' => 'ЄДРПОУ/ІПН', 'bank_name' => 'Банк', 'iban' => 'IBAN', 'mfo' => 'МФО',
    ];

    /**
     * Викликається з поля, що редагується на місці. Повертає ['ok' => bool, 'value' => збережений текст].
     * Недопустиме значення не зберігається — користувач бачить повідомлення, поле повертається до старого.
     */
    public function saveField(string $model, ?int $id, string $field, ?string $value): array
    {
        /** @var Supplier $supplier */
        $supplier = $this->getRecord();

        abort_unless(SupplierResource::canEdit($supplier), 403);

        $rules = $this->rules()[$model][$field] ?? null;
        abort_if($rules === null, 422);

        $value = trim((string) $value);
        $value = $value === '' ? null : $value;

        $isPhone = $model === 'contact' && in_array($field, self::PHONE_FIELDS, true);

        // «Залишки маски» (+38 () рахуємо порожнім полем.
        if ($isPhone) {
            $value = Phone::normalize($value) === null ? null : $value;
        }

        // Посилання без «https://» доповнюємо самі, щоб не змушувати його вводити.
        if ($value !== null && in_array($field, ['website', 'request_form_url'], true) && ! preg_match('~^https?://~i', $value)) {
            $value = 'https://'.$value;
        }

        // Telegram: номер перевіряємо за маскою, нік (@name) пропускаємо як є.
        if ($field === 'telegram' && $value !== null && ! preg_match('/[^\d\s+().\-]/u', $value)) {
            $rules[] = self::PHONE_RULE;
        }

        $validator = Validator::make(
            [$field => $value],
            [$field => $rules],
            ['regex' => Phone::ERROR],
            [$field => self::LABELS[$field] ?? $field],
        );

        if ($validator->fails()) {
            Notification::make()->title('Не збережено')->body($validator->errors()->first())->danger()->send();

            return ['ok' => false, 'value' => null];
        }

        $target = match ($model) {
            'supplier' => $supplier,
            'contact' => $supplier->contacts()->findOrFail($id),
            'profile' => $supplier->paymentProfiles()->findOrFail($id),
        };

        $target->update([$field => $value]);

        // Назад віддаємо те, що реально збереглось, у вигляді для екрана.
        return ['ok' => true, 'value' => $isPhone ? Phone::format($target->fresh()->{$field}) : (string) ($value ?? '')];
    }

    /** Перемикач «Працюємо з ним» у шапці картки: зберігається одразу. */
    public function setActive(bool $active): void
    {
        /** @var Supplier $supplier */
        $supplier = $this->getRecord();

        abort_unless(SupplierResource::canEdit($supplier), 403);

        $supplier->update(['is_active' => $active]);

        Notification::make()
            ->title($active ? 'Позначено: працюємо з цим постачальником' : 'Позначено: не працюємо (лише картка)')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('До списку')
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(SupplierResource::getUrl('index')),

            // Тимчасовий міст, поки менеджери ще працюють у старій CRM (див. LegacySupplierBridge).
            // Раніше це був перемикач у формі; тепер — окрема дія, доступна, поки постачальника ще немає в старій CRM.
            Action::make('pushToLegacy')
                ->label('Додати в стару CRM')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription('Тимчасово, поки менеджери ще працюють у старій системі. Додає постачальника і до старої CRM; повторно це зробити не можна.')
                ->visible(fn (): bool => $this->getRecord()->is_active && $this->getRecord()->legacy_id === null && SupplierResource::canEdit($this->getRecord()))
                ->action(function (): void {
                    app(LegacySupplierBridge::class)->pushToLegacy($this->getRecord());
                    $this->getRecord()->refresh();
                }),
        ];
    }

    /** «Додати контакт»: одразу повна форма контактної особи (усі поля, як у картці). */
    public function addContactAction(): Action
    {
        return Action::make('addContact')
            ->label('Додати контакт')
            ->modalHeading('Новий контакт')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Додати')
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('name')->label("Ім'я")->prefixIcon('heroicon-o-user')->required()->maxLength(255),
                    TextInput::make('position')->label('Посада')->prefixIcon('heroicon-o-briefcase')->maxLength(255),
                    Phone::field('phone', 'Основний телефон')->prefixIcon('heroicon-o-phone'),
                    Phone::field('phone2', 'Додатковий телефон')->prefixIcon('heroicon-o-device-phone-mobile'),
                    TextInput::make('email')->label('Електронна пошта')->prefixIcon('heroicon-o-envelope')->email()->maxLength(255)->columnSpanFull(),
                    Phone::field('viber', 'Viber (номер телефону)')->prefixIcon('heroicon-o-chat-bubble-left-right')
                        ->suffixAction(self::copyPhoneAction('viber')),
                    TextInput::make('telegram')->label('Telegram (номер або @нік)')->prefixIcon('heroicon-o-at-symbol')->maxLength(50)
                        ->suffixAction(self::copyPhoneAction('telegram')),
                    Textarea::make('comment')->label('Коментар')->rows(2)->maxLength(5000)->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data): void {
                $this->getRecord()->contacts()->create($data);
            });
    }

    /** Кнопка в полі форми: підставляє основний телефон у Viber/Telegram. */
    private static function copyPhoneAction(string $field): Action
    {
        return Action::make('copyPhoneTo'.$field)
            ->icon('heroicon-o-clipboard-document')
            ->tooltip('Скопіювати основний номер')
            ->action(function (\Filament\Schemas\Components\Utilities\Get $get, \Filament\Schemas\Components\Utilities\Set $set) use ($field): void {
                $set($field, $get('phone'));
            });
    }

    public function deleteContactAction(): Action
    {
        return Action::make('deleteContact')
            ->label('Видалити контакт')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Видалити контакт?')
            ->modalDescription('Контакт буде видалено без можливості відновлення.')
            ->action(function (array $arguments): void {
                $this->getRecord()->contacts()->whereKey($arguments['id'] ?? 0)->delete();
            });
    }

    /** «Додати платіжний профіль»: повна форма реквізитів платника. */
    public function addPaymentProfileAction(): Action
    {
        return Action::make('addPaymentProfile')
            ->label('Додати платіжний профіль')
            ->modalHeading('Новий платіжний профіль')
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Додати')
            ->schema([
                Grid::make(2)->schema([
                    TextInput::make('payer_name')->label('Платник (ФОП/юр. особа)')->prefixIcon('heroicon-o-building-library')->required()->maxLength(255),
                    TextInput::make('tax_id')->label('ЄДРПОУ/ІПН')->prefixIcon('heroicon-o-identification')->maxLength(50),
                    TextInput::make('bank_name')->label('Банк')->prefixIcon('heroicon-o-banknotes')->maxLength(255),
                    TextInput::make('iban')->label('IBAN')->prefixIcon('heroicon-o-credit-card')->maxLength(34),
                    TextInput::make('mfo')->label('МФО')->prefixIcon('heroicon-o-hashtag')->maxLength(10),
                    Textarea::make('comment')->label('Коментар')->rows(2)->maxLength(5000)->columnSpanFull(),
                ]),
            ])
            ->action(function (array $data): void {
                $this->getRecord()->paymentProfiles()->create($data);
            });
    }

    public function deletePaymentProfileAction(): Action
    {
        return Action::make('deletePaymentProfile')
            ->label('Видалити платіжний профіль')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Видалити платіжний профіль?')
            ->modalDescription('Профіль буде видалено без можливості відновлення.')
            ->action(function (array $arguments): void {
                $this->getRecord()->paymentProfiles()->whereKey($arguments['id'] ?? 0)->delete();
            });
    }
}
