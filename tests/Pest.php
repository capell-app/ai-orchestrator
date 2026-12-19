<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Tests\AIOrchestratorTestCase;
use Capell\AiSpendCaps\Tests\AiSpendCapsTestCase;

pest()->extend(AIOrchestratorTestCase::class)->group('ai-orchestrator')->in('Arch', 'Feature', 'Fixtures', 'Integration', 'Support', 'Unit');
pest()->extend(AiSpendCapsTestCase::class)->group('ai-orchestrator', 'ai-spend-caps')->in('SpendCaps');
