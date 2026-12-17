<?php

namespace App\Services\Ai;

interface AiProvider
{
    /** Verify the configured provider and model without a generation request. */
    public function check(): string;

    /** @return array{data: array, model: string, input_tokens: ?int, output_tokens: ?int} */
    public function generate(string $instructions, array $context, array $schema): array;
}
