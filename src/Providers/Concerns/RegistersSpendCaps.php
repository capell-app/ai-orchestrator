<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Providers\Concerns;

use Capell\Admin\Data\AdminSurfaceContributionData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\AiSpendCaps\Guardrails\SpendCapPolicyGuardrail;
use Capell\AiSpendCaps\Guardrails\SpendCapProviderCallGuard;
use Capell\AiSpendCaps\Settings\SpendCapSettings;

trait RegistersSpendCaps
{
    /** Read on every use, so a queue worker follows a changed limit without a restart. */
    protected function registerSpendCapBindings(): void
    {
        $this->app->bind(SpendCapSettings::class, static fn (): SpendCapSettings => SpendCapSettings::current());
    }

    protected function bootSpendCaps(): void
    {
        // Core finds pages in src/Filament/Pages only, so this one has to be named to get an address in the admin.
        CapellAdmin::contributeToAdminSurface(AdminSurfaceContributionData::page(AiUsagePage::class));

        $this->callAfterResolving(
            AIOrchestratorPolicyGuardrailRegistry::class,
            static function (AIOrchestratorPolicyGuardrailRegistry $registry): void {
                $registry->register('spend-caps', resolve(SpendCapPolicyGuardrail::class));
                $registry->registerProviderCallGuard('spend-caps', resolve(SpendCapProviderCallGuard::class));
            },
        );
    }
}
