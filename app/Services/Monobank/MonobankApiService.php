<?php

namespace App\Services\Monobank;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Особистий API Monobank (https://api.monobank.ua/docs/), лише читання. Ключ — заголовок X-Token.
 * Кожен метод банк дозволяє не частіше ніж 1 раз на 60 секунд; виписка — не більше 31 доби і 500 операцій.
 */
class MonobankApiService
{
    private const BASE_URL = 'https://api.monobank.ua';

    public function clientInfo(string $token): array
    {
        return $this->get($token, '/personal/client-info');
    }

    public function statement(string $token, string $accountId, int $from, int $to): array
    {
        return $this->get($token, "/personal/statement/{$accountId}/{$from}/{$to}");
    }

    private function get(string $token, string $path): array
    {
        try {
            $response = Http::timeout(15)->withHeaders(['X-Token' => $token])->get(self::BASE_URL.$path);
        } catch (ConnectionException) {
            throw new MonobankException('Немає зв’язку з Monobank.');
        }

        if (! $response->successful()) {
            throw new MonobankException(match ($response->status()) {
                401, 403 => 'Банк не прийняв ключ. Перевірте, чи він скопійований повністю.',
                429 => 'Банк просить зачекати: не частіше 1 запиту на хвилину.',
                default => 'Monobank відповів помилкою '.$response->status().'.',
            });
        }

        return (array) $response->json();
    }
}
