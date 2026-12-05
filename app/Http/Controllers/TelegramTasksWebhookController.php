<?php

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramConfirmations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Вебхук бота «Помічник БТВ»: Telegram викликає цю адресу одразу, коли менеджер натиснув Start або кнопку.
 * Доступ лише з правильним секретом в заголовку X-Telegram-Bot-Api-Secret-Token (TELEGRAM_TASKS_WEBHOOK_SECRET).
 * Завжди відповідає 200, щоб Telegram не повторював запит; збій лише пишеться в лог.
 */
class TelegramTasksWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramConfirmations $telegram): JsonResponse
    {
        $expected = (string) config('telegram.tasks_webhook_secret');
        $given = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        try {
            $telegram->processUpdate($request->all());
        } catch (\Throwable $e) {
            Log::warning('Telegram вебхук: помилка обробки', ['error' => $e::class]);
        }

        return response()->json(['ok' => true]);
    }
}
