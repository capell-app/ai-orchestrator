<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Core\Models\Media;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorExecutionResultData;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

final class NotifyImageDoctorFinalFailureAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ImageDoctorExecutionContext $context,
        ImageDoctorRequest $request,
        ?string $notifiableClass,
        int|string|null $notifiableKey,
        ?string $executionId = null,
    ): void {
        if ($notifiableClass !== $context->actorClass
            || (string) $notifiableKey !== (string) $context->actorKey
            || ! is_subclass_of($context->actorClass, Model::class)) {
            return;
        }

        DB::transaction(function () use ($context, $request, $executionId): void {
            // Serialise duplicate terminal callbacks and recheck current access.
            $actor = $context->actorClass::query()->whereKey($context->actorKey)->lockForUpdate()->first();
            Media::query()->whereKey($context->mediaId)->lockForUpdate()->first();

            if (! $actor instanceof Model) {
                return;
            }

            try {
                $media = ResolveAuthorizedImageDoctorMediaAction::run($context);
            } catch (RuntimeException) {
                return;
            }

            $digest = $request->applicationDigest($context);

            $notification = Notification::make()
                ->title(__('capell-ai-orchestrator::media-ai.final_failure'))
                ->body(__('capell-ai-orchestrator::media-ai.final_failure_next_step', ['image' => e($media->name)]))
                ->danger();

            RecordImageDoctorOutcomeNotificationAction::run(
                $context,
                ImageDoctorExecutionResultData::failed($digest, (string) __('capell-ai-orchestrator::media-ai.final_failure')),
                $notification,
                $context->actorClass,
                $context->actorKey,
                $executionId,
            );
        });
    }
}
