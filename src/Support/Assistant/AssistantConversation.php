<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Assistant;

use Filament\Facades\Filament;
use Illuminate\Support\Str;

/**
 * The conversation itself is kept in the browser tab and nowhere on the server. This is the mark it is kept under: a new
 * one for each sign-in and each person, so a tab shows nobody what was said before somebody signed out.
 */
final class AssistantConversation
{
    private const string SESSION_KEY = 'capell-ai-orchestrator.assistant-conversation';

    public static function mark(): string
    {
        $random = session()->get(self::SESSION_KEY);

        if (! is_string($random)) {
            $random = Str::random(40);
            session()->put(self::SESSION_KEY, $random);
        }

        return hash('sha256', $random . '|' . Filament::auth()->id());
    }
}
