<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Support;

use Capell\AIOrchestrator\Data\Ai\ProviderCallDenialData;
use Capell\AiSpendCaps\Actions\BuildSpendReportAction;
use Capell\AiSpendCaps\Actions\SendSpendWarningAction;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Carbon\CarbonImmutable;

/**
 * Works out whether a request would go ahead, reading the settings fresh each time so long-running
 * queue workers and Octane pick up a changed budget without a restart.
 */
final class SpendCapChecker
{
    /**
     * Returns the translated reason a request is refused, or null when it may go ahead.
     */
    public function denial(int|string|null $userId): ?string
    {
        return $this->providerCallDenial($userId)?->message();
    }

    public function providerCallDenial(int|string|null $userId): ?ProviderCallDenialData
    {
        $settings = resolve(SpendCapSettings::class);
        $now = CarbonImmutable::now();

        if ($settings->monthly_budget > 0) {
            $month = BuildSpendReportAction::run($now->startOfMonth(), $now->startOfMonth()->addMonth())->total;

            SendSpendWarningAction::run($settings, $month);

            if ($settings->hard_stop && $month >= $settings->monthly_budget) {
                return new ProviderCallDenialData('capell-ai-orchestrator::spend-caps.denied_monthly_budget');
            }
        }

        if ($settings->hard_stop && $settings->per_user_daily_limit > 0 && $userId !== null) {
            $day = BuildSpendReportAction::run($now->startOfDay(), $now->startOfDay()->addDay(), $userId)->total;

            if ($day >= $settings->per_user_daily_limit) {
                return new ProviderCallDenialData('capell-ai-orchestrator::spend-caps.denied_daily_limit');
            }
        }

        return null;
    }
}
