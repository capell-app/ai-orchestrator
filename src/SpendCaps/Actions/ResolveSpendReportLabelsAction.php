<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Actions;

use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns the ids a spend report groups by into names an administrator recognises: the report keeps ids so caps and
 * totals stay exact, and the usage page shows these labels instead of raw numbers.
 *
 * @method static array<string, string> run(array<string, float> $spendById, string $kind)
 */
final class ResolveSpendReportLabelsAction
{
    use AsFake;
    use AsObject;

    public const string USERS = 'user';

    public const string SITES = 'site';

    /**
     * @param  array<string, float>  $spendById  Spend keyed by id, or by the "system" and "none" placeholders.
     * @return array<string, string> Label keyed by the same id.
     */
    public function handle(array $spendById, string $kind): array
    {
        $ids = array_values(array_filter(array_map(strval(...), array_keys($spendById)), ctype_digit(...)));
        $names = $ids === [] ? [] : $this->names($ids, $kind);
        $labels = [];

        foreach (array_keys($spendById) as $key) {
            $key = (string) $key;
            $labels[$key] = match (true) {
                $key === 'system' => (string) __('capell-ai-orchestrator::spend-caps.usage_label_system'),
                $key === 'none' => (string) __('capell-ai-orchestrator::spend-caps.usage_label_no_site'),
                isset($names[$key]) => $names[$key],
                default => $kind === self::USERS
                    ? (string) __('capell-ai-orchestrator::spend-caps.usage_label_deleted_user', ['id' => $key])
                    : (string) __('capell-ai-orchestrator::spend-caps.usage_label_deleted_site', ['id' => $key]),
            };
        }

        return $labels;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids, string $kind): array
    {
        $names = [];

        if ($kind === self::SITES) {
            foreach (Site::query()->whereKey($ids)->get(['id', 'name']) as $site) {
                $name = $site->getAttribute('name');

                $key = $site->getKey();

                if (is_string($name) && $name !== '' && (is_int($key) || is_string($key))) {
                    $names[(string) $key] = $name;
                }
            }

            return $names;
        }

        $class = config('auth.providers.users.model');

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            return $names;
        }

        foreach ($class::query()->whereKey($ids)->get() as $user) {
            $key = $user->getKey();

            if (! is_int($key) && ! is_string($key)) {
                continue;
            }

            // Only the display name is shown: the usage page is not a place to list people's email addresses.
            $name = $user->getAttribute('name');
            $names[(string) $key] = is_string($name) && $name !== ''
                ? $name
                : (string) __('capell-ai-orchestrator::spend-caps.usage_label_unnamed_user', ['id' => (string) $key]);
        }

        return $names;
    }
}
