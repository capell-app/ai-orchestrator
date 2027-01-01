<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Admin\Support\MediaScope;
use Capell\Core\Models\Media;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Support\NullImageDoctor;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static int run(string $operation = 'improve', string $instructions = '', ?string $locale = null, ?int $limit = null, bool $missingAltOnly = true, ?string $model = null, ?string $notifiableClass = null, int|string|null $notifiableKey = null, ?Model $actor = null, bool $overwriteMetadata = false)
 */
final class QueueBatchImageDoctorRequestsAction
{
    use AsFake;
    use AsObject;

    private const int QUOTA_WINDOW_SECONDS = 86400;

    public function handle(
        string $operation = 'improve',
        string $instructions = '',
        ?string $locale = null,
        ?int $limit = null,
        bool $missingAltOnly = true,
        ?string $model = null,
        ?string $notifiableClass = null,
        int|string|null $notifiableKey = null,
        ?Model $actor = null,
        bool $overwriteMetadata = false,
    ): int {
        // Without a configured provider every queued job would fail after using up the
        // allowance, so the batch is refused before anything is queued.
        if (resolve(ImageDoctor::class) instanceof NullImageDoctor) {
            throw new RuntimeException((string) __('capell-ai-orchestrator::media-ai.batch_provider_unavailable'));
        }

        $request = new ImageDoctorRequest(
            operation: $operation,
            instructions: $instructions,
            locale: $locale,
            model: $model,
            overwriteMetadata: $overwriteMetadata,
        );

        $actor ??= auth()->user();

        if (! $actor instanceof Model || ! $actor instanceof Authenticatable) {
            throw new RuntimeException('Batch image doctor requests require an authenticated persisted actor.');
        }

        $actorKey = $actor->getKey();

        if (! is_int($actorKey) && ! is_string($actorKey)) {
            throw new RuntimeException('Batch image doctor actor does not have a stable key.');
        }

        // Every queued request is a paid provider call: an explicit limit is capped at
        // the configured maximum, and each request claims one unit of the actor's
        // rolling 24-hour allowance before it is queued. The claim is an atomic
        // increment, so concurrent batches cannot both take the last units.
        $quotaKey = $this->dailyQuotaKey($actor, $actorKey);
        $dailyQuota = $this->dailyQuota();

        if ($dailyQuota === 0) {
            throw new RuntimeException((string) __('capell-ai-orchestrator::media-ai.batch_quota_disabled'));
        }

        if (! $this->hasAllowanceLeft($quotaKey, $dailyQuota)) {
            throw new RuntimeException($this->quotaReachedMessage($quotaKey));
        }

        $queued = 0;
        $boundedLimit = min(max(1, $limit ?? $this->defaultLimit()), $this->maximumLimit());

        foreach ($this->query($missingAltOnly, $locale)->cursor() as $media) {
            if (! MediaScope::actorCanUseMedia($actor, $media) || ! Gate::forUser($actor)->allows('update', $media)) {
                continue;
            }

            if (! $this->claimAllowance($quotaKey, $dailyQuota)) {
                break;
            }

            // Every actor on a site shares the site's daily allowance; when it is spent the
            // actor's unit is returned and images on other sites can still be queued.
            if (! $this->claimAllowance($this->siteQuotaKey($media), $this->dailySiteQuota())) {
                RateLimiter::decrement($quotaKey, self::QUOTA_WINDOW_SECONDS);

                continue;
            }

            $context = CaptureImageDoctorExecutionContextAction::run($media, $actor);

            QueueImageDoctorRequestAction::run(
                context: $context,
                request: $request,
                notifiableClass: $notifiableClass ?? $actor::class,
                notifiableKey: $notifiableKey ?? $actorKey,
            );

            $queued++;

            if ($queued >= $boundedLimit) {
                break;
            }
        }

        return $queued;
    }

    /**
     * @return Builder<Media>
     */
    private function query(bool $missingAltOnly, ?string $locale): Builder
    {
        return Media::query()
            ->where('mime_type', 'like', 'image/%')
            // An image Image Doctor generated has no alt text of its own, so without this the
            // next missing-alt batch would send each edit back for another paid request.
            ->whereNull('custom_properties->capell_media_ai->source_media_id')
            ->when($missingAltOnly, fn (Builder $query): Builder => $this->missingAltQuery($query, $locale))
            ->oldest('id');
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    private function missingAltQuery(Builder $query, ?string $locale): Builder
    {
        $languageCode = ResolveImageDoctorLanguageAction::run($locale)->code
            ?? ($locale !== null && $locale !== '' ? $locale : app()->getLocale());

        return $query->whereDoesntHave('translations', function (Builder $query) use ($languageCode): void {
            $query
                ->whereHas('language', fn (Builder $query): Builder => $query->where('code', $languageCode))
                ->whereNotNull('meta->alt')
                ->where('meta->alt', '!=', '');
        });
    }

    private function defaultLimit(): int
    {
        $limit = config('capell-media-ai.image_doctor.batch.limit', 50);

        return is_numeric($limit) ? max(1, (int) $limit) : 50;
    }

    private function maximumLimit(): int
    {
        $limit = config('capell-media-ai.image_doctor.batch.max_limit', 100);

        return is_numeric($limit) ? max(1, (int) $limit) : 100;
    }

    private function dailyQuota(): int
    {
        $quota = config('capell-media-ai.image_doctor.batch.daily_quota_per_actor', 500);

        return is_numeric($quota) ? max(0, (int) $quota) : 500;
    }

    private function dailySiteQuota(): int
    {
        $quota = config('capell-media-ai.image_doctor.batch.daily_quota_per_site', 2000);

        return is_numeric($quota) ? max(0, (int) $quota) : 2000;
    }

    private function siteQuotaKey(Media $media): string
    {
        $media->loadMissing('model');

        $owner = $media->model;
        $siteKey = $owner instanceof Model ? (new CaptureImageDoctorExecutionContextAction)->siteKey($owner) : null;

        return 'capell-media-ai:image-doctor-batch:site:' . ($siteKey === null ? 'none' : (string) $siteKey);
    }

    private function hasAllowanceLeft(string $quotaKey, int $dailyQuota): bool
    {
        $used = RateLimiter::attempts($quotaKey);

        return $dailyQuota > (is_numeric($used) ? (int) $used : 0);
    }

    /**
     * Atomically takes one unit of the allowance; gives it back when another caller
     * spent the last unit first.
     */
    private function claimAllowance(string $quotaKey, int $dailyQuota): bool
    {
        if (RateLimiter::increment($quotaKey, self::QUOTA_WINDOW_SECONDS) <= $dailyQuota) {
            return true;
        }

        RateLimiter::decrement($quotaKey, self::QUOTA_WINDOW_SECONDS);

        return false;
    }

    private function quotaReachedMessage(string $quotaKey): string
    {
        return (string) __('capell-ai-orchestrator::media-ai.batch_daily_quota_reached', [
            'seconds' => RateLimiter::availableIn($quotaKey),
        ]);
    }

    private function dailyQuotaKey(Model $actor, int|string $actorKey): string
    {
        return sprintf('capell-media-ai:image-doctor-batch:%s:%s', $actor::class, (string) $actorKey);
    }
}
