<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Carbon\CarbonImmutable;

/**
 * What Capell knows about the models of each AI service, from the makers' own pages, read on 29 December 2026:
 *
 * - https://developers.openai.com/api/docs/models, /deprecations and /guides/latest-model
 * - https://platform.claude.com/docs/en/about-claude/models/overview, /model-deprecations and
 *   /build-with-claude/thinking/reference/configuration
 * - https://aistudio.google.com/docs/latest-model, /deprecations and /troubleshooting
 * - https://ollama.com/library/gemma4
 */
final class AiModels
{
    /** The model of a service when nobody chose one. */
    private const array RECOMMENDED = [
        'openai' => 'gpt-6-luna',
        'anthropic' => 'claude-sonnet-5-6',
        'gemini' => 'gemini-helium',
        'ollama' => 'gemma4',
    ];

    /** How the names of a maker's models begin. Ollama serves models of any maker, OpenAI's open gpt-oss among them. */
    private const array NAMES = [
        'openai' => '/^(gpt-(?!oss)|chatgpt|o[134](-|$))/',
        'anthropic' => '/^claude/',
        'gemini' => '/^gemini/',
    ];

    /**
     * The models that take a temperature. Newer ones refuse it or, at Google, ignore it and may refuse it later, so a
     * model that is not known here is sent none.
     */
    private const array TAKES_TEMPERATURE = [
        'openai' => '/^(gpt-4|gpt-3\.5|chatgpt-4o)/',
        'anthropic' => '/^claude-(3|(opus|sonnet)-4-6|(opus|sonnet|haiku)-4-5|(opus|sonnet)-4-(0|1|2025))/',
        'gemini' => '/^gemini-(1|2)/',
        'ollama' => '/./',
    ];

    /** The model for pictures, which only OpenAI's part of Capell makes. The page names no end for it. */
    private const string RECOMMENDED_FOR_PICTURES = 'gpt-image-2.6-flare';

    /** The day a service switches a model off. Google sends requests for its 2.5 models on to newer ones, so they are not here. */
    private const array SWITCHED_OFF = [
        '/^gpt-5(-mini|-nano)?(-2025-08-07)?$/' => '2026-12-11',
        '/^o3(-2025-04-16)?$/' => '2026-12-11',
        '/^(o1(-2024-12-17)?|o3-mini(-2025-01-31)?|o4-mini(-2025-04-16)?)$/' => '2026-10-23',
        '/^(gpt-4(-0613|-1106-preview)?|gpt-4-turbo(-2024-04-09)?|gpt-3\.5-turbo(-0125)?)$/' => '2026-10-23',
        '/^(gpt-4\.1-nano(-2025-04-14)?|gpt-4o-2024-05-13)$/' => '2026-10-23',
        '/^chatgpt-4o-latest$/' => '2026-02-17',
        '/^gpt-4o(-mini)?(-2024-\d\d-\d\d)?$/' => '2027-01-14',
        '/^gpt-4\.1(-mini)?(-2025-04-14)?$/' => '2027-01-14',
        '/^gpt-5\.1(-2025-11-13)?$/' => '2027-04-01',
        '/^gpt-5\.4-nano(-2026-03-17)?$/' => '2027-04-01',
        '/^claude-opus-4-5(-20251101)?$/' => '2027-01-22',
        '/^claude-sonnet-4-5(-20250929)?$/' => '2026-11-30',
        '/^claude-opus-4-1(-20250805)?$/' => '2026-08-05',
        '/^claude-(opus|sonnet)-4-20250514$/' => '2026-06-15',
        '/^claude-3-haiku-20240307$/' => '2026-04-20',
        '/^claude-3-(5-haiku-20241022|7-sonnet-20250219)$/' => '2026-02-19',
        '/^claude-3-opus-20240229$/' => '2026-01-05',
        '/^claude-3-5-sonnet-(20240620|20241022)$/' => '2025-10-28',
        '/^dall-e-[23]$/' => '2026-05-12',
        '/^gpt-image-1$/' => '2026-10-23',
        '/^(gpt-image-1-mini|gpt-image-1\.5(-2025-12-16)?|chatgpt-image-latest)$/' => '2026-12-01',
        '/^gpt-image-2(-2026-04-21)?$/' => '2027-02-10',
        '/^gemini-2\.0-flash(-lite)?(-001)?$/' => '2026-06-01',
        '/^gemini-3\.1-flash-lite$/' => '2027-05-07',
    ];

    public static function service(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            'anthropic' => 'anthropic',
            'gemini', 'google' => 'gemini',
            'ollama' => 'ollama',
            default => 'openai',
        };
    }

    public static function recommended(string $provider): string
    {
        return self::RECOMMENDED[self::service($provider)];
    }

    /** The model that makes a picture: the chosen one, unless there is none or its maker has switched it off already. */
    public static function forPictures(mixed $chosen): string
    {
        return is_string($chosen) && trim($chosen) !== '' && self::switchedOffOn($chosen)?->isPast() !== true
            ? trim($chosen)
            : self::RECOMMENDED_FOR_PICTURES;
    }

    /** Whether a model is of another service than this one. A name nobody knows may be anything, so it is not. */
    public static function belongsElsewhere(string $provider, string $model): bool
    {
        $service = self::service($provider);

        foreach (self::NAMES as $owner => $names) {
            if (preg_match($names, strtolower(trim($model))) === 1) {
                return $owner !== $service;
            }
        }

        return false;
    }

    /**
     * The first model that was chosen and is one of this service; otherwise the recommended one. Where a site allows
     * only some models, one of those takes its place.
     *
     * @param  list<string>  $allowed
     */
    public static function choose(string $provider, array $allowed, mixed ...$chosen): string
    {
        foreach ($chosen as $model) {
            if (is_string($model) && trim($model) !== '' && ! self::belongsElsewhere($provider, $model)) {
                return trim($model);
            }
        }

        $recommended = self::recommended($provider);

        if ($allowed === [] || in_array($recommended, $allowed, true)) {
            return $recommended;
        }

        $fitting = array_values(array_filter($allowed, static fn (string $model): bool => ! self::belongsElsewhere($provider, $model)));

        // One that stays goes before one that its maker switches off, whatever their order in the list.
        return array_find($fitting, static fn (string $model): bool => ! self::switchedOffOn($model) instanceof CarbonImmutable)
            ?? $fitting[0]
            ?? $recommended;
    }

    public static function takesTemperature(string $provider, string $model): bool
    {
        return preg_match(self::TAKES_TEMPERATURE[self::service($provider)], strtolower(trim($model))) === 1;
    }

    /** Whether a model may think before it answers. What it thinks counts towards the length limit of the answer. */
    public static function mayThinkFirst(string $provider, string $model): bool
    {
        return match (self::service($provider)) {
            'ollama' => false,
            // These take a temperature and think as well.
            'gemini' => preg_match('/^gemini-(1|2\.0)/', strtolower(trim($model))) !== 1,
            default => ! self::takesTemperature($provider, $model),
        };
    }

    /** Whether a model that thinks first can be told not to. The page of GPT-6 names these three. */
    public static function canAnswerAtOnce(string $provider, string $model): bool
    {
        return self::service($provider) === 'openai' && preg_match('/^gpt-6(\.1-terra|-sol|-luna)$/', strtolower(trim($model))) === 1;
    }

    /** The day the service switches this model off, when it has announced one. */
    public static function switchedOffOn(string $model): ?CarbonImmutable
    {
        foreach (self::SWITCHED_OFF as $names => $day) {
            if (preg_match($names, strtolower(trim($model))) === 1) {
                return CarbonImmutable::parse($day);
            }
        }

        return null;
    }
}
