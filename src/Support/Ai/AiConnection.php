<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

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
            return resolve(PrismProvider::class)->hasCredentials();
        } catch (Throwable) {
            return false;
        }
    }
}
