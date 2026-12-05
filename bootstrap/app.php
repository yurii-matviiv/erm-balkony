<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel's default guest redirect targets a route named "login",
        // which doesn't exist here — Filament registers its own panel
        // login route instead. Without this, any `auth`-protected route
        // outside the panel (e.g. /lead-export) throws
        // RouteNotFoundException for guests instead of redirecting.
        $middleware->redirectGuestsTo('/admin/login');

        // «Повернутись у свій акаунт» лише повертає у власний акаунт, шкоди від підробленого
        // запиту немає; без CSRF-токена кнопка не ламається на застарілій сторінці (419).
        $middleware->preventRequestForgery(except: ['impersonate/leave', 'api/telegram/tasks-webhook']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
