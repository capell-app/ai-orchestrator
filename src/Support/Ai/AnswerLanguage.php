<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Capell\Core\Models\Language;

/**
 * Tells the provider which language version of the page the words are for. The prompts are written in English, so a
 * provider given an empty page or a few keywords would answer in English.
 */
final class AnswerLanguage
{
    public static function addTo(string $systemPrompt, int $languageId): string
    {
        $language = $languageId > 0 ? Language::query()->find($languageId) : null;

        if (! $language instanceof Language) {
            return $systemPrompt;
        }

        return mb_rtrim($systemPrompt) . "\n\n" . sprintf(
            'Write the answer in this language, also when these instructions, the keywords or the material are in another one: %s (%s).',
            $language->name,
            $language->code,
        );
    }
}
