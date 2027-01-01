<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Data;

/** How the test of an AI service went, in words for the person who pressed the button. */
final readonly class AiServiceTestData
{
    private function __construct(
        public bool $answered,
        public bool $refused,
        public string $message,
    ) {}

    public static function answered(string $message): self
    {
        return new self(answered: true, refused: false, message: $message);
    }

    /** The service did not take the request, so AI would not work with these settings. */
    public static function refused(string $message): self
    {
        return new self(answered: false, refused: true, message: $message);
    }

    /** Nothing was sent, so nothing is known about the key. */
    public static function notAsked(string $message): self
    {
        return new self(answered: false, refused: false, message: $message);
    }
}
