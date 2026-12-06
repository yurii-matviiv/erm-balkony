<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Telegram\BotActivity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Натискання посилання з повідомлення АІ-помічника: записати й переслати далі. Адреса підписана (middleware signed). */
class TelegramGoController extends Controller
{
    public function __invoke(Request $request, BotActivity $activity): RedirectResponse
    {
        $user = User::find((int) $request->query('u'));
        $to = (string) $request->query('to');

        if ($user) {
            $activity->click($user, $request->query('s'), parse_url($to, PHP_URL_PATH) ?: $to);
        }

        return redirect()->away($to);
    }
}
