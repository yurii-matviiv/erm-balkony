<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Telegram\TelegramConfirmations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Адрес для старої CRM: чи підключив менеджер Telegram і яке його персональне посилання (docs/modules/telegram.md).
 * Лише читає. Доступ за ключем TELEGRAM_LEGACY_API_KEY (заголовок X-Api-Key). Менеджера шукаємо за legacy_id,
 * тобто за номером користувача в старій CRM. Відповідь: {required, linked, url}.
 */
class LegacyTelegramStatusController extends Controller
{
    public function __invoke(Request $request, TelegramConfirmations $telegram): JsonResponse
    {
        $expected = (string) config('telegram.legacy_api_key');
        $given = (string) $request->header('X-Api-Key', '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        $user = User::query()->where('legacy_id', (int) $request->query('legacy_id'))->first();

        // Невідомий користувач або роль, якій Telegram не потрібен (напр. установщик): нічого не показувати.
        if (! $user || ! $user->hasAnyRole(TelegramConfirmations::ROLES)) {
            return $this->reply(['required' => false, 'linked' => false, 'url' => null]);
        }

        $linked = filled($user->telegram_chat_id);

        return $this->reply([
            'required' => true,
            'linked' => $linked,
            'url' => $linked ? null : $telegram->linkUrl($user),
        ]);
    }

    private function reply(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'no-store');
    }
}
