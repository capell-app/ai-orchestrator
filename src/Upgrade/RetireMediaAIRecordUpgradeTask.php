<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Upgrade;

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Override;

/**
 * Composer swaps Media AI for AI Orchestrator, but a site's installed record still names Media AI, and a record with
 * no package behind it shows as drift on the extensions screen. This clears that record. Image editing is on unless
 * the switch says otherwise, so a site that had turned Media AI off gets the switch saved as off.
 *
 * AI Spend Caps is replaced too; its settings migration moves the saved limits and clears its record.
 */
final class RetireMediaAIRecordUpgradeTask implements UpgradeTaskContract
{
    public const string TAG = 'capell.upgrade-tasks';

    /** @var list<string> */
    public const array FORMER_PACKAGES = ['capell-app/media-ai'];

    #[Override]
    public function label(): string
    {
        return (string) __('capell-ai-orchestrator::package.upgrade_retire_media_ai');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        $former = CapellExtension::query()->whereIn('composer_name', self::FORMER_PACKAGES)->get();

        if ($former->isNotEmpty() && $former->doesntContain('status', ExtensionStatusEnum::Enabled)) {
            $this->keepImageEditingOff();
        }

        $former->each(static fn (CapellExtension $extension): ?bool => $extension->delete());

        return true;
    }

    /** A switch someone has already saved is their choice and stays. */
    private function keepImageEditingOff(): void
    {
        $settings = resolve(AIOrchestratorSettings::class);

        if (array_key_exists('media_ai', $settings->prompts)) {
            return;
        }

        $settings->prompts = [...$settings->prompts, 'media_ai' => false];
        $settings->save();
    }
}
