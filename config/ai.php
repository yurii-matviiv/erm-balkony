<?php

use App\Services\Ai\Capabilities\LeadBrief;
use App\Services\Ai\Capabilities\MorningGreetingWriter;

return [
    'enabled' => (bool) env('BTV_AI_ENABLED', false),

    'anthropic' => [
        'key' => env('BTV_ANTHROPIC_API_KEY'),
        'model' => env('BTV_ANTHROPIC_MODEL'),
        'timeout' => (int) env('BTV_AI_TIMEOUT', 25),
    ],

    'limits' => [
        'per_actor_per_minute' => (int) env('BTV_AI_USER_PER_MINUTE', 2),
        'per_project_per_minute' => (int) env('BTV_AI_PROJECT_PER_MINUTE', 10),
    ],

    // The server registers capabilities. Request data cannot select a PHP class or model.
    'capabilities' => [
        'lead.brief' => LeadBrief::class,
        // Системні (без користувача), лише AiGateway::runSystem: ранкове привітання.
        'morning.greeting' => MorningGreetingWriter::class,
    ],
];
