<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Listeners\Ai;

use Capell\AIOrchestrator\Events\Ai\AiGenerationFailed;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Illuminate\Support\Facades\Log;

class NotifyAiFailure
{
    public function handle(AiGenerationFailed $event): void
    {
        Log::warning('AI generation failed', [
            'action' => $event->actionClass,
            'error' => resolve(PrismProvider::class)->withoutKey($event->exception->getMessage()),
        ]);
    }
}
