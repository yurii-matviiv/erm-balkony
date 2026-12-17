<?php

namespace App\Services\Ai;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;

/** Shared module entry point: authorized facts in, a validated draft out. */
final class AiGateway
{
    public function __construct(private readonly AiProvider $provider) {}

    /** @return array{data: array, model: string, input_tokens: ?int, output_tokens: ?int} */
    public function run(string $name, User $actor, Model $record): array
    {
        if (! config('ai.enabled')) {
            throw new AiException('AI вимкнено в цій ERM.');
        }
        $class = config('ai.capabilities', [])[$name] ?? null;
        if (! is_string($class) || ! is_subclass_of($class, AiCapability::class)) {
            throw new AiException('Цей сценарій AI не зареєстрований.');
        }

        /** @var AiCapability $capability */
        $capability = app($class);
        $context = $capability->context($actor, $record);
        if (strlen(json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 6000) {
            throw new AiException('Модуль передав забагато даних для одного запиту AI.');
        }

        // Charge a slot before calling the provider, including failed calls.
        $userKey = 'btv-ai:actor:'.$actor->getAuthIdentifier();
        $projectKey = 'btv-ai:project';
        if (RateLimiter::tooManyAttempts($userKey, max(1, (int) config('ai.limits.per_actor_per_minute')))
            || RateLimiter::tooManyAttempts($projectKey, max(1, (int) config('ai.limits.per_project_per_minute')))) {
            throw new AiException('Досягнуто ліміту AI. Спробуйте за хвилину.');
        }
        RateLimiter::hit($userKey, 60);
        RateLimiter::hit($projectKey, 60);

        $result = $this->provider->generate($capability->instructions(), $context, $capability->schema());
        $result['data'] = $capability->validate($result['data']);

        return $result;
    }

    /**
     * Системний запуск без користувача й запису (планові звіти, напр. ранкове привітання). Той самий контракт: назву
     * сценарію знає лише код, модуль передає ЗНЕОСОБЛЕНІ факти, результат перевіряє validate() сценарію. Ліміт лише проєктний.
     *
     * @return array{data: array, model: string, input_tokens: ?int, output_tokens: ?int}
     */
    public function runSystem(string $name, array $context): array
    {
        if (! config('ai.enabled')) {
            throw new AiException('AI вимкнено в цій ERM.');
        }
        $class = config('ai.capabilities', [])[$name] ?? null;
        if (! is_string($class) || ! is_subclass_of($class, AiCapability::class)) {
            throw new AiException('Цей сценарій AI не зареєстрований.');
        }
        if (strlen(json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 6000) {
            throw new AiException('Модуль передав забагато даних для одного запиту AI.');
        }

        $projectKey = 'btv-ai:project';
        if (RateLimiter::tooManyAttempts($projectKey, max(1, (int) config('ai.limits.per_project_per_minute')))) {
            throw new AiException('Досягнуто ліміту AI. Спробуйте за хвилину.');
        }
        RateLimiter::hit($projectKey, 60);

        /** @var AiCapability $capability */
        $capability = app($class);
        $result = $this->provider->generate($capability->instructions(), $context, $capability->schema());
        $result['data'] = $capability->validate($result['data']);

        return $result;
    }
}
