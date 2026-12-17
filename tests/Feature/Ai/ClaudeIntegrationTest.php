<?php

namespace Tests\Feature\Ai;

use App\Models\Lead;
use App\Models\User;
use App\Services\Ai\AiException;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiProvider;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class ClaudeIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set([
            'ai.enabled' => true,
            'ai.anthropic.key' => 'synthetic-test-key-not-real',
            'ai.anthropic.model' => 'claude-test',
            'ai.limits.per_actor_per_minute' => 2,
            'ai.limits.per_project_per_minute' => 10,
        ]);
        Http::preventStrayRequests();
    }

    public function test_default_check_only_fetches_model_metadata(): void
    {
        Http::fake(['https://api.anthropic.com/v1/models/claude-test' => Http::response(['id' => 'claude-test'])]);

        $this->artisan('ai:check')->expectsOutputToContain('claude-test')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->hasHeader('x-api-key', 'synthetic-test-key-not-real'));
    }

    public function test_sample_only_sends_synthetic_data_and_validates_result(): void
    {
        Http::fake([
            'https://api.anthropic.com/v1/models/claude-test' => Http::response(['id' => 'claude-test']),
            'https://api.anthropic.com/v1/messages' => $this->reply(['ok' => true]),
        ]);

        $this->artisan('ai:check', ['--sample' => true])->expectsOutputToContain('Синтетичний запит пройшов')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['messages'][0]['content'] === '{"test":true}'
            && $request['output_config']['format']['type'] === 'json_schema');
    }

    public function test_real_lead_scenario_only_sends_allowed_facts_and_does_not_write(): void
    {
        [$actor, $lead] = $this->makeLead();
        Http::fake(['https://api.anthropic.com/v1/messages' => $this->reply([
            'summary' => 'Запису на замір немає.',
            'next_question' => 'Чи потрібен замір?',
        ])]);

        $result = app(AiGateway::class)->run('lead.brief', $actor, $lead);
        $this->assertSame('Чи потрібен замір?', $result['data']['next_question']);
        $this->assertSame(8, $result['input_tokens']);
        $this->assertSame(7, $result['output_tokens']);
        Http::assertSent(function (Request $request): bool {
            $sent = $request['messages'][0]['content'];
            $context = json_decode($sent, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame([
                'stage', 'status', 'profile', 'application_type', 'is_restoration_program', 'has_measurement_record', 'has_order',
            ], array_keys($context));
            $this->assertStringNotContainsString('PRIVATE', $sent);
            $this->assertFalse($context['has_measurement_record']);
            $this->assertFalse($context['has_order']);
            $this->assertFalse($request->offsetExists('tools'));

            return true;
        });
        $this->assertSame('PRIVATE NOTE', $lead->fresh()->comment);
        $this->assertSame('open', $lead->fresh()->status);
    }

    public function test_manager_cannot_run_ai_for_another_managers_lead_even_with_general_view_permission(): void
    {
        [$actor, $lead] = $this->makeLead(managerId: 99);
        Http::fake();

        try {
            app(AiGateway::class)->run('lead.brief', $actor, $lead);
            $this->fail('An out-of-scope record was accepted.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
        }
    }

    public function test_additional_keys_from_model_are_rejected_locally(): void
    {
        [$actor, $lead] = $this->makeLead();
        Http::fake(['https://api.anthropic.com/v1/messages' => $this->reply([
            'summary' => 'Стан заявки.',
            'next_question' => null,
            'update' => true,
        ])]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('не відповідає формату');
        app(AiGateway::class)->run('lead.brief', $actor, $lead);
    }

    public function test_unauthenticated_or_unconfigured_provider_is_not_called(): void
    {
        Http::fake();
        config()->set('ai.enabled', false);
        $this->artisan('ai:check')->expectsOutputToContain('вимкнено')->assertFailed();
        config()->set(['ai.enabled' => true, 'ai.anthropic.key' => null]);
        $this->artisan('ai:check')->expectsOutputToContain('окремий ключ')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_http_error_does_not_leak_vendor_body_or_retry(): void
    {
        Http::fake(['https://api.anthropic.com/v1/models/claude-test' => Http::response(['private' => 'SECRET RESPONSE'], 403)]);
        try {
            app(AiProvider::class)->check();
            $this->fail('403 unexpectedly accepted.');
        } catch (AiException $error) {
            $this->assertStringContainsString('відхилив доступ', $error->getMessage());
            $this->assertStringNotContainsString('SECRET RESPONSE', $error->getMessage());
            Http::assertSentCount(1);
        }
    }

    public function test_actor_limit_stops_second_generation_after_network_failure(): void
    {
        [$actor, $lead] = $this->makeLead();
        config()->set('ai.limits.per_actor_per_minute', 1);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('synthetic timeout');
        });
        $gateway = app(AiGateway::class);
        try {
            $gateway->run('lead.brief', $actor, $lead);
            $this->fail('Timeout unexpectedly passed.');
        } catch (AiException $error) {
            $this->assertStringContainsString('автоматично не повторюється', $error->getMessage());
        }
        $this->assertSame(1, $attempts);
        $this->expectExceptionMessage('Досягнуто ліміту');
        $gateway->run('lead.brief', $actor, $lead);
    }

    private function reply(array $data): PromiseInterface
    {
        return Http::response([
            'stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR)]],
            'usage' => ['input_tokens' => 8, 'output_tokens' => 7],
        ]);
    }

    private function makeLead(int $managerId = 7): array
    {
        Schema::create('leads', function (Blueprint $table): void {
            $table->id();
            $table->integer('manager_id');
            foreach (['stage', 'status', 'profile', 'application_type', 'comment', 'site_street'] as $field) {
                $table->string($field)->nullable();
            }
        });
        foreach (['orders', 'lead_measurements'] as $tableName) {
            Schema::create($tableName, function (Blueprint $table): void {
                $table->id();
                $table->integer('lead_id');
            });
        }
        $id = \DB::table('leads')->insertGetId([
            'manager_id' => $managerId,
            'stage' => 'contacted',
            'status' => 'open',
            'profile' => 'rehau_70',
            'application_type' => 'new',
            'comment' => 'PRIVATE NOTE',
            'site_street' => 'PRIVATE ADDRESS',
        ]);
        $actor = new class extends User
        {
            public function getActiveRoleName(): ?string
            {
                return 'Менеджер';
            }
        };
        $actor->id = 7;
        $policy = \Mockery::mock(\Illuminate\Contracts\Auth\Access\Gate::class);
        $policy->shouldReceive('allows')->with('view', \Mockery::type(Lead::class))->andReturn(true);
        Gate::shouldReceive('forUser')->with($actor)->andReturn($policy);

        return [$actor, Lead::query()->findOrFail($id)];
    }
}
