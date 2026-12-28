<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Listeners\Ai;

use Capell\AIOrchestrator\Events\Ai\AiGenerationCompleted;
use Illuminate\Support\Facades\Log;

class LogAiGeneration
{
    public function handle(AiGenerationCompleted $event): void
    {
        Log::info('AI generation completed', [
            'action' => $event->actionClass,
            // Never the text itself: it can hold real email addresses and phone numbers.
            'characters' => is_string($event->result) ? mb_strlen($event->result) : null,
        ]);
    }
}
