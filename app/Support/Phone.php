<?php

namespace App\Support;

use Filament\Forms\Components\TextInput;

/**
 * ЄДИНИЙ стандарт телефонних номерів у ERM (docs/ui/standards.md, розділ 4.6).
 *
 *  - У БАЗІ номер лежить як 12 цифр без плюса і пробілів: 380671234567 (так само, як у старій CRM).
 *  - На ЕКРАНІ (показ і введення) — завжди +38 (067) 123-45-67.
 *  - Маска введення — одна на всю систему: Phone::MASK.
 *
 * Нові поля з телефоном робити через Phone::field() (форми Filament) або <x-inline-edit mask="phone">,
 * а в моделі підключати PhoneCast. Власних масок і власного чищення цифр не вигадувати.
 */
class Phone
{
    /** Маска введення (Alpine x-mask): «0» — літерал, тому перша цифра завжди 0. */
    public const MASK = '+38 (099) 999-99-99';

    /** Повний номер у масці, як його бачить користувач. */
    public const INPUT_REGEX = '/^\+38 \(0\d{2}\) \d{3}-\d{2}-\d{2}$/';

    public const INPUT_REGEX_ALPINE = '^\+38 \(0\d{2}\) \d{3}-\d{2}-\d{2}$';

    public const ERROR = 'Введіть номер повністю: +38 (0XX) XXX-XX-XX.';

    /**
     * Те, що йде в базу: 380XXXXXXXXX. Порожнє (і «залишки маски» на кшталт «+38 (») → null.
     * Якщо в полі не номер (є літери чи інші символи, наприклад старі заглушки), повертає його без змін.
     */
    public static function normalize(mixed $raw): ?string
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return null;
        }

        if (preg_match('/[^\d\s+().\-]/u', $raw)) {
            return $raw;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (in_array($digits, ['', '3', '38'], true)) {
            return null;
        }

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '38'.$digits;
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '80')) {
            $digits = '3'.$digits;
        } elseif (strlen($digits) === 9) {
            $digits = '380'.$digits;
        }

        return $digits;
    }

    /** Те, що бачить користувач: +38 (067) 123-45-67. Якщо це не український номер із 12 цифр — як є. */
    public static function format(mixed $value): string
    {
        $value = trim((string) $value);

        if (! preg_match('/^380(\d{2})(\d{3})(\d{2})(\d{2})$/', preg_replace('/\D+/', '', $value) ?? '', $m) || preg_match('/[^\d\s+().\-]/u', $value)) {
            return $value;
        }

        return sprintf('+38 (0%s) %s-%s-%s', $m[1], $m[2], $m[3], $m[4]);
    }

    /** Цифри для посилань tel:, Viber, Telegram: 380671234567. */
    public static function digits(mixed $value): string
    {
        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    /**
     * Пошук у таблицях за телефоном: людина може вставити номер так, як бачить його на екрані
     * (+38 (067) 123-45-67) або набрати частину цифр — шукаємо за цифрами, бо в базі 380XXXXXXXXX.
     * Якщо в пошуковому слові немає цифр (шукають за ім'ям) — ця колонка нічого не знаходить.
     */
    public static function applySearch(\Illuminate\Database\Eloquent\Builder $query, string $column, string $search): \Illuminate\Database\Eloquent\Builder
    {
        $digits = self::digits($search);

        return $digits === '' ? $query->whereRaw('1 = 0') : $query->where($column, 'like', '%'.$digits.'%');
    }

    /** Поле телефону для форм Filament: маска, перевірка, показ у масці, збереження як 380XXXXXXXXX. */
    public static function field(string $name = 'phone', string $label = 'Телефон'): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->tel()
            ->mask(self::MASK)
            ->placeholder('+38 (0__) ___-__-__')
            ->maxLength(19)
            ->regex(self::INPUT_REGEX)
            ->validationMessages(['regex' => self::ERROR])
            ->formatStateUsing(fn ($state): string => self::format($state))
            ->dehydrateStateUsing(fn ($state): ?string => self::normalize($state));
    }
}
