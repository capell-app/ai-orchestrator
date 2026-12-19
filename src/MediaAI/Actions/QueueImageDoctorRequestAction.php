<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorExecutionResultData;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Jobs\RunImageDoctorJob;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static ImageDoctorExecutionResultData run(ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ?string $notifiableClass = null, int|string|null $notifiableKey = null)
 */
final class QueueImageDoctorRequestAction
{
    use AsFake;
    use AsObject;

    public function handle(
        ImageDoctorExecutionContext $context,
        ImageDoctorRequest $request,
        ?string $notifiableClass = null,
        int|string|null $notifiableKey = null,
    ): ImageDoctorExecutionResultData {
        dispatch(new RunImageDoctorJob(
            context: $context,
            operation: $request->operation,
            instructions: $request->instructions,
            locale: $request->locale,
            model: $request->model,
            notifiableClass: $notifiableClass,
            notifiableKey: $notifiableKey,
            overwriteMetadata: $request->overwriteMetadata,
        ));

        return ImageDoctorExecutionResultData::queued(
            $request->applicationDigest($context),
            (string) __('capell-ai-orchestrator::media-ai.queued'),
        );
    }
}
