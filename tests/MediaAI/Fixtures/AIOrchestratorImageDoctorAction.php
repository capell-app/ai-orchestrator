<?php

declare(strict_types=1);

namespace Capell\MediaAI\Tests\Fixtures;

use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use RuntimeException;

final class AIOrchestratorImageDoctorAction
{
    public static ?AIOrchestratorRunData $lastRun = null;

    public static bool $shouldFail = false;

    public static function lastRun(): ?AIOrchestratorRunData
    {
        return self::$lastRun;
    }

    /**
     * @return array{successful: bool, message: string, alt_text: string, caption: string}
     */
    public static function run(AIOrchestratorRunData $run): array
    {
        self::$lastRun = $run;

        if (self::$shouldFail) {
            throw new RuntimeException('Fixture image doctor failure.');
        }

        return [
            'successful' => true,
            'message' => 'Doctor finished through AI Orchestrator',
            'alt_text' => 'Restored archival portrait.',
            'caption' => 'Archival portrait restored while preserving the original crop.',
        ];
    }
}
