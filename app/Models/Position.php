<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Посада співробітника (менеджер з продажу, замірник, бухгалтер…). Не залежить від ролі.
 * Див. docs/arch/positions.md.
 */
class Position extends Model
{
    protected $fillable = ['key', 'name', 'sort'];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
