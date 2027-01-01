<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Enums;

/** The AI services a site can be connected to. The value is what the settings and Prism call them. */
enum AiService: string
{
    case Claude = 'anthropic';
    case Gpt = 'openai';
    case Gemini = 'gemini';
    case Ollama = 'ollama';

    public function label(): string
    {
        return match ($this) {
            self::Claude => 'Claude',
            self::Gpt => 'GPT',
            self::Gemini => 'Gemini',
            self::Ollama => 'Ollama',
        };
    }

    public function maker(): string
    {
        return match ($this) {
            self::Claude => 'Anthropic',
            self::Gpt => 'OpenAI',
            self::Gemini => 'Google',
            self::Ollama => 'Ollama',
        };
    }

    /** Ollama runs on the site's own server, without a key and without a bill. */
    public function needsKey(): bool
    {
        return $this !== self::Ollama;
    }

    /** What the place is called where the maker hands out keys. */
    public function keyPlace(): string
    {
        return match ($this) {
            self::Claude => 'Claude Console',
            self::Gpt => 'OpenAI Platform',
            self::Gemini => 'Google AI Studio',
            self::Ollama => '',
        };
    }

    public function keyUrl(): string
    {
        return match ($this) {
            self::Claude => 'https://platform.claude.com/keys/api-keys',
            self::Gpt => 'https://platform.openai.com/api-keys',
            self::Gemini => 'https://aistudio.google.com/api-keys',
            self::Ollama => '',
        };
    }

    /**
     * The models to choose from beside the recommended one: a stronger or a cheaper one. Any other name can be typed.
     *
     * @return array<string, string>
     */
    public function models(): array
    {
        return match ($this) {
            self::Claude => ['claude-sonnet-5-6' => 'Claude Sonnet 5.6', 'claude-opus-5-6' => 'Claude Opus 5.6', 'claude-haiku-5-5' => 'Claude Haiku 5.5'],
            self::Gpt => ['gpt-6-luna' => 'GPT-6 Luna', 'gpt-6.1-terra' => 'GPT-6.1 Terra', 'gpt-6.2-sol' => 'GPT-6.2 Sol'],
            self::Gemini => ['gemini-helium' => 'Gemini Helium', 'gemini-3.8-flash' => 'Gemini 3.8 Flash'],
            self::Ollama => ['gemma4' => 'Gemma 4'],
        };
    }
}
