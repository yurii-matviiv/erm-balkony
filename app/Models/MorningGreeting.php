<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ранкове привітання дня (одне на дату) і «пам'ять» помічника. docs/modules/morning-greeting.md */
class MorningGreeting extends Model
{
    protected $fillable = ['date', 'text', 'topic', 'status', 'facts', 'model', 'input_tokens', 'output_tokens'];

    protected $casts = ['date' => 'date', 'facts' => 'array'];
}
