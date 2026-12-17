<?php

namespace App\Services\Ai;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

interface AiCapability
{
    /**
     * Authorize this actor for this record and return only explicitly allowed facts.
     * Throw an AuthorizationException before returning context for an inaccessible record.
     */
    public function context(User $actor, Model $record): array;

    public function instructions(): string;

    public function schema(): array;

    /** Local validation: return only expected, normalized output. */
    public function validate(array $result): array;
}
