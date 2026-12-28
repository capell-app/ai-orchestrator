<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Events\Ai\AiGenerationCompleted;
use Capell\AIOrchestrator\Listeners\Ai\LogAiGeneration;
use Illuminate\Support\Facades\Log;

it('logs that text was written, without the text, which can hold real contact details', function (): void {
    $log = Log::spy();

    (new LogAiGeneration)->handle(new AiGenerationCompleted('WriteText', 'Call +44 20 7946 0958', []));

    $log->shouldHaveReceived('info')->once()->with('AI generation completed', ['action' => 'WriteText', 'characters' => 21]);
});
