<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Actions;

use Capell\AiSpendCaps\Events\AiSpendWarningReached;
use Capell\AiSpendCaps\Notifications\AiSpendWarningNotification;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Sends the budget warning once per calendar month, the first time spend passes the threshold.
 */
class SendSpendWarningAction
{
    use AsFake;
    use AsObject;

    public function handle(SpendCapSettings $settings, float $monthSpend): bool
    {
        if ($settings->monthly_budget <= 0 || $settings->warning_percent <= 0) {
            return false;
        }

        $threshold = $settings->monthly_budget * $settings->warning_percent / 100;

        if ($monthSpend < $threshold) {
            return false;
        }

        if ($settings->warning_email === '') {
            return false;
        }

        // Cache::add is atomic, so two runs crossing the threshold together send one warning.
        $key = 'capell-ai-spend-caps:warning:' . now()->format('Y-m');

        if (! Cache::add($key, true, now()->endOfMonth())) {
            return false;
        }

        try {
            event(new AiSpendWarningReached($monthSpend, $settings->monthly_budget, $settings->warning_percent));

            $currency = config('capell-ai-spend-caps.currency', 'USD');

            Notification::route('mail', $settings->warning_email)->notify(new AiSpendWarningNotification(
                $monthSpend,
                $settings->monthly_budget,
                $settings->warning_percent,
                is_string($currency) ? $currency : 'USD',
            ));
        } catch (Throwable $throwable) {
            // A mail outage must never stop the AI run that crossed the threshold; try again on the next run.
            Cache::forget($key);
            report($throwable);

            return false;
        }

        return true;
    }
}
