<?php

namespace App\Console\Commands;

use App\Services\Ai\AiException;
use App\Services\Ai\AiProvider;
use Illuminate\Console\Command;

final class CheckErmAi extends Command
{
    protected $signature = 'ai:check {--sample : Send one paid synthetic generation, without CRM data}';

    protected $description = 'Check the dedicated Claude connection for this ERM';

    public function handle(AiProvider $provider): int
    {
        try {
            $model = $provider->check();
            $this->info('Claude: модель доступна. '.$model);
            if ($this->option('sample')) {
                $result = $provider->generate('Для тесту поверни поле ok зі значенням true.', ['test' => true], [
                    'type' => 'object',
                    'properties' => ['ok' => ['type' => 'boolean']],
                    'required' => ['ok'],
                    'additionalProperties' => false,
                ]);
                if ($result['data'] !== ['ok' => true]) {
                    throw new AiException('Зразок не відповідає контрольному формату.');
                }
                $this->info('Синтетичний запит пройшов; дані CRM не надсилалися.');
            }
        } catch (AiException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
