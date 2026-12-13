<?php

namespace App\Models;

use App\Casts\PhoneCast;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single contact person at a supplier. Always edited inline through the
 * parent Supplier's form (Filament Repeater), never as a standalone screen.
 */
#[Fillable(['supplier_id', 'name', 'position', 'phone', 'phone2', 'email', 'viber', 'telegram', 'comment'])]
class SupplierContact extends Model
{
    protected function casts(): array
    {
        return [
            'phone' => PhoneCast::class,
            'phone2' => PhoneCast::class,
            'viber' => PhoneCast::class,
            'telegram' => PhoneCast::class,
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
