<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\AIOrchestrator\Actions\Ai\AssertProviderCallAllowedAction;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\Core\Models\Media;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorAppliedOutputData;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorExecutionResultData;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Enums\ImageDoctorExecutionOutcome;
use Capell\MediaAI\Exceptions\ImageDoctorSourceUnavailable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static ImageDoctorExecutionResultData run(ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ?string $notifiableClass = null, int|string|null $notifiableKey = null, ?string $executionId = null)
 */
final class ExecuteImageDoctorRequestAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ImageDoctorExecutionContext $context,
        ImageDoctorRequest $request,
        ?string $notifiableClass = null,
        int|string|null $notifiableKey = null,
        ?string $executionId = null,
    ): ImageDoctorExecutionResultData {
        $applicationDigest = $request->applicationDigest($context);

        // The run itself has no acting user, so the limit of the person who asked is checked here.
        try {
            AssertProviderCallAllowedAction::run($request->model ?? '', $context->actorKey);
        } catch (AIOrchestratorPolicyGuardrailException $aiOrchestratorPolicyGuardrailException) {
            $result = ImageDoctorExecutionResultData::refused($applicationDigest, $aiOrchestratorPolicyGuardrailException->getMessage());
            $this->notify($context, $result, $notifiableClass, $notifiableKey, $executionId);

            return $result;
        }

        try {
            $media = ResolveAuthorizedImageDoctorMediaAction::run($context);
        } catch (ImageDoctorSourceUnavailable) {
            // The person may have lost access, so the notice does not name the image.
            $result = ImageDoctorExecutionResultData::refused(
                $applicationDigest,
                (string) __('capell-ai-orchestrator::media-ai.source_unavailable'),
            );
            $this->notify($context, $result, $notifiableClass, $notifiableKey, $executionId);

            return $result;
        }

        // The dispatch identifier stays the same across retries, so a provider that honours
        // the idempotency key does not charge twice. Older payloads fall back to the digest.
        $providerResult = resolve(ImageDoctor::class)->doctor(
            $media,
            $request->withLocale(ResolveImageDoctorLanguageAction::run($request->locale)->code ?? $request->locale)->withExecutionId($executionId ?? $applicationDigest),
        );

        if (! $providerResult->successful) {
            $message = $providerResult->message ?? (string) __('capell-ai-orchestrator::media-ai.provider_failed');

            if ($providerResult->retryable) {
                return ImageDoctorExecutionResultData::failed($applicationDigest, $message);
            }

            // The provider may already have charged for this request, so it is not retried.
            $result = ImageDoctorExecutionResultData::refused($applicationDigest, $message);
            $this->notify($context, $result, $notifiableClass, $notifiableKey, $executionId);

            return $result;
        }

        // Commit accepted output and its durable outcome together, so a timeout
        // after application cannot later announce that nothing was applied.
        return DB::transaction(function () use ($context, $request, $providerResult, $applicationDigest, $notifiableClass, $notifiableKey, $executionId): ImageDoctorExecutionResultData {
            Media::query()->whereKey($context->mediaId)->lockForUpdate()->first();

            $outputApplied = ApplyImageDoctorOutputAction::run($context, $request, $providerResult);

            if ($outputApplied === null) {
                $result = ImageDoctorExecutionResultData::refused(
                    $applicationDigest,
                    (string) __('capell-ai-orchestrator::media-ai.output_refused'),
                );
                $this->notify($context, $result, $notifiableClass, $notifiableKey, $executionId);

                return $result;
            }

            $message = $providerResult->message ?? (string) __('capell-ai-orchestrator::media-ai.success');
            $result = $outputApplied->isGenerated()
                ? ImageDoctorExecutionResultData::reviewable($applicationDigest, $message, $outputApplied)
                : ImageDoctorExecutionResultData::applied($applicationDigest, $message, $outputApplied);

            $this->notify($context, $result, $notifiableClass, $notifiableKey, $executionId);

            return $result;
        });
    }

    private function notify(
        ImageDoctorExecutionContext $context,
        ImageDoctorExecutionResultData $result,
        ?string $notifiableClass,
        int|string|null $notifiableKey,
        ?string $executionId,
    ): void {
        $notification = Notification::make('capell_media_ai_image_doctor_completed')
            ->title($result->message);

        if ($result->output instanceof ImageDoctorAppliedOutputData) {
            $target = Media::query()->find($result->output->resultMediaId);
            $source = Media::query()->find($result->output->sourceMediaId);
            if ($target instanceof Media && $source instanceof Media) {
                $resource = AdminSurfaceLookup::resource(ResourceEnum::Media);
                $operation = $result->output->operation;
                $notification->body((string) __('capell-ai-orchestrator::media-ai.output_summary', [
                    'source' => e($source->name),
                    'operation' => e((string) match ($operation) {
                        'remove_background' => __('capell-ai-orchestrator::media-ai.operations.remove_background'),
                        'remove_object' => __('capell-ai-orchestrator::media-ai.operations.remove_object'),
                        'restore' => __('capell-ai-orchestrator::media-ai.operations.restore'),
                        'upscale' => __('capell-ai-orchestrator::media-ai.operations.upscale'),
                        default => __('capell-ai-orchestrator::media-ai.operations.improve'),
                    }),
                    'fields' => $result->output->metadataFields === [] ? (string) __('capell-ai-orchestrator::media-ai.metadata_unchanged') : implode(', ', array_map(static fn (string $field): string => (string) match ($field) {
                        'alt' => __('capell-ai-orchestrator::media-ai.field_alt'),
                        'caption' => __('capell-ai-orchestrator::media-ai.field_caption'),
                        default => '',
                    }, $result->output->metadataFields)),
                ]))->actions([
                    Action::make('open_result')
                        ->label($result->output->isGenerated() ? __('capell-ai-orchestrator::media-ai.open_generated') : __('capell-ai-orchestrator::media-ai.review_updated'))
                        ->url($resource::getUrl('edit', ['record' => $target])),
                ]);
            }
        }

        match ($result->outcome) {
            ImageDoctorExecutionOutcome::Refused => $notification->warning(),
            ImageDoctorExecutionOutcome::Failed => $notification->danger(),
            default => $notification->success(),
        };

        if ($notifiableClass === null || $notifiableKey === null) {
            $notification->send();

            return;
        }

        RecordImageDoctorOutcomeNotificationAction::run(
            $context,
            $result,
            $notification,
            $notifiableClass,
            $notifiableKey,
            $executionId,
        );
    }
}
