<?php

use App\Support\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Єдиний формат телефонів (docs/ui/standards.md, 4.6): у базі 380XXXXXXXXX.
 * Раніше кандидати лежали як «+380…», а публічна форма вакансій шукала кандидата за точним рядком.
 * Міграція ідемпотентна: що вже в стандарті або не схоже на номер (старі заглушки) — не чіпає.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->normalize('candidates', ['phone']);
        $this->normalize('clients', ['phone', 'phone2', 'viber']);
        $this->normalize('users', ['phone', 'additional_phone']);
    }

    public function down(): void
    {
        // Повернути старі формати неможливо й не потрібно.
    }

    private function normalize(string $table, array $columns): void
    {
        DB::table($table)->select(array_merge(['id'], $columns))->orderBy('id')->chunkById(500, function ($rows) use ($table, $columns): void {
            foreach ($rows as $row) {
                $changes = [];

                foreach ($columns as $column) {
                    $old = $row->{$column};
                    $new = Phone::normalize($old);

                    if ($new !== null && $new !== $old) {
                        $changes[$column] = $new;
                    }
                }

                if ($changes !== []) {
                    DB::table($table)->where('id', $row->id)->update($changes);
                }
            }
        });
    }
};
