<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JsonException;

/** One Claude client for the whole ERM. No model tools, redirects, or automatic paid retries. */
final class AnthropicProvider implements AiProvider
{
    private const URL = 'https://api.anthropic.com/v1';

    public function check(): string
    {
        [$client, $model] = $this->connection();
        $response = $this->request(fn () => $client->get(self::URL.'/models/'.rawurlencode($model)));

        $resolved = $response->json('id');
        if (! is_string($resolved) || ! preg_match('/\Aclaude-[a-z0-9.:-]{1,90}\z/i', $resolved)) {
            throw new AiException('Claude не підтвердив ідентифікатор моделі.');
        }

        return $resolved;
    }

    public function generate(string $instructions, array $context, array $schema): array
    {
        [$client, $model] = $this->connection();
        $response = $this->request(fn () => $client->post(self::URL.'/messages', [
            'model' => $model,
            'max_tokens' => 500,
            'system' => $instructions,
            'messages' => [[
                'role' => 'user',
                'content' => json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]],
            'output_config' => ['format' => ['type' => 'json_schema', 'schema' => $schema]],
        ]));

        $blocks = $response->json('content');
        if ($response->json('stop_reason') !== 'end_turn' || ! is_array($blocks)) {
            throw new AiException('Claude не повернув завершений результат.');
        }
        $text = '';
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new AiException('Claude повернув результат у неочікуваному форматі.');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw new AiException('Claude не повернув очікуваний JSON-об’єкт.');
        }

        return [
            'data' => $data,
            'model' => $model,
            'input_tokens' => $this->tokenCount($response->json('usage.input_tokens')),
            'output_tokens' => $this->tokenCount($response->json('usage.output_tokens')),
        ];
    }

    /** @return array{PendingRequest, string} */
    private function connection(): array
    {
        if (! config('ai.enabled')) {
            throw new AiException('AI вимкнено в цій ERM.');
        }
        $key = trim((string) config('ai.anthropic.key'));
        $model = trim((string) config('ai.anthropic.model'));
        if ($key === '' || ! preg_match('/\Aclaude-[a-z0-9.:-]{1,90}\z/i', $model)) {
            throw new AiException('Задайте окремий ключ і коректний ідентифікатор моделі Claude для цієї ERM.');
        }

        return [
            Http::acceptJson()->asJson()->withHeaders([
                'x-api-key' => $key,
                'anthropic-version' => '2023-06-01',
            ])->connectTimeout(5)->timeout(max(5, min(60, (int) config('ai.anthropic.timeout'))))->withoutRedirecting(),
            $model,
        ];
    }

    private function request(callable $send): Response
    {
        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new AiException('Claude зараз недоступний. Запит автоматично не повторюється.');
        }

        if (! $response->successful()) {
            // Never expose the vendor body: it can contain submitted data or details about the account.
            throw new AiException(match ($response->status()) {
                401, 403 => 'Claude відхилив доступ. Перевірте окремий API-ключ цієї ERM і його права.',
                404 => 'Модель Claude недоступна для цього підключення.',
                429 => 'Claude обмежив частоту запитів. Спробуйте ще раз пізніше.',
                default => 'Claude не виконав запит. Перевірте налаштування або спробуйте пізніше.',
            });
        }

        return $response;
    }

    private function tokenCount(mixed $value): ?int
    {
        return is_int($value) && $value >= 0 ? $value : null;
    }
}
