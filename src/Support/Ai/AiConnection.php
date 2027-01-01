<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Throwable;

/**
 * Whether an AI provider is connected. Admin screens hide their AI buttons until it is,
 * so a site without a key shows no AI interface at all.
 */
final class AiConnection
{
    public static function connected(): bool
    {
        try {
            return self::isSwitchedOn() && resolve(PrismProvider::class)->hasCredentials();
        } catch (Throwable) {
            return false;
        }
    }

    /** Somebody can save a service without switching AI on, or switch it off and keep the key. Until then it is on. */
    public static function isSwitchedOn(): bool
    {
        try {
            return (bool) (resolve(AIOrchestratorSettings::class)->prompts['switched_on'] ?? true);
        } catch (MissingSettings) {
            return true;
        }
    }

    /** Whether the connected provider has to be paid. Ollama is connected without a key and is free. */
    public static function isPaid(): bool
    {
        return resolve(AIOrchestratorSettings::class)->ai_provider !== 'ollama' && self::connected();
    }

    /** The assistant in the page editor is there for everyone who edits pages, so a paid provider needs a monthly limit first. */
    public static function answersPageQuestions(): bool
    {
        return self::connected() && ! self::needsMonthlyLimit();
    }

    public static function needsMonthlyLimit(): bool
    {
        return self::isPaid() && SpendCapSettings::current()->monthly_budget <= 0.0;
    }
}
