<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Settings;

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** The spend limits saved on the AI settings screen, held with AI Orchestrator's other settings. */
class SpendCapSettings
{
    /** The monthly budget filled in when a site connects its first key and has none, in the configured currency. */
    public const int FIRST_KEY_MONTHLY_BUDGET = 10;

    /** What the settings screen shows, and what applies, until someone saves a limit. */
    public const array DEFAULTS = [
        'spend_monthly_budget' => 0.0,
        'spend_per_user_daily_limit' => 0.0,
        'spend_hard_stop' => true,
        'spend_warning_percent' => 80,
        'spend_warning_email' => '',
    ];

    /** Most that may be spent in a calendar month, in the configured currency. 0 means no limit. */
    public float $monthly_budget = 0.0;

    /** Most one person may spend in a day. 0 means no limit. */
    public float $per_user_daily_limit = 0.0;

    /** When on, AI runs are refused once a limit is reached. When off, limits only warn. */
    public bool $hard_stop = true;

    /** Percentage of the monthly budget at which the warning email is sent. */
    public int $warning_percent = 80;

    public string $warning_email = '';

    /** A site whose settings are not migrated yet has no limits. Any other failure is raised, so a limit is never skipped in silence. */
    public static function current(): self
    {
        try {
            return self::fromSaved(resolve(AIOrchestratorSettings::class)->prompts);
        } catch (MissingSettings) {
            return new self;
        }
    }

    /** @param  array<string, mixed>  $saved */
    public static function fromSaved(array $saved): self
    {
        $values = [...self::DEFAULTS, ...array_intersect_key($saved, self::DEFAULTS)];
        $email = $values['spend_warning_email'];

        $settings = new self;
        $settings->monthly_budget = self::number($values['spend_monthly_budget']);
        $settings->per_user_daily_limit = self::number($values['spend_per_user_daily_limit']);
        $settings->hard_stop = (bool) $values['spend_hard_stop'];
        $settings->warning_percent = (int) self::number($values['spend_warning_percent']);
        $settings->warning_email = is_string($email) ? $email : '';

        return $settings;
    }

    /** Number fields come back from the browser as strings. */
    private static function number(mixed $value): float
    {
        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }
}
