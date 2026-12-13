<?php

namespace App\Casts;

use App\Support\Phone;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Телефон у моделі: що б не прийшло (маска, пробіли, 067…, +38…), у базу піде 380XXXXXXXXX.
 * Читається як лежить у базі. Єдиний стандарт: App\Support\Phone.
 */
class PhoneCast implements CastsAttributes
{
    /** Для колонок NOT NULL (клієнт, кандидат) пишемо '' замість null: передати 'required'. */
    public function __construct(private readonly string $mode = 'nullable')
    {
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return Phone::normalize($value) ?? ($this->mode === 'required' ? '' : null);
    }
}
