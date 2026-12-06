<?php

namespace App\Http\Controllers;

use App\Services\Telegram\BotActivity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Натискання посилання з повідомлення АІ-помічника: перевірити підпис, записати й переслати далі (BotActivity). */
class TelegramGoController extends Controller
{
    public function __invoke(Request $request, BotActivity $activity): RedirectResponse
    {
        $params = array_map('strval', $request->only(['l', 'u', 's', 'to']));
        abort_unless(hash_equals($activity->signature($params), (string) $request->query('sig')), 403);

        $to = $params['to'] ?? '';
        if ($user = $activity->resolveUser($params)) {
            $activity->click($user, $params['s'] ?? null, $to);
        }

        return redirect()->away($to);
    }
}
