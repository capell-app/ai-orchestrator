<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\MediaAI\Data\ImageDoctorAppliedOutputData;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Compatibility entry point for callers that only need to know whether output was applied. */
final class ApplyImageDoctorMetadataAction
{
    use AsFake;
    use AsObject;

    public function handle(ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ImageDoctorResult $result): bool
    {
        return ApplyImageDoctorOutputAction::run($context, $request, $result) instanceof ImageDoctorAppliedOutputData;
    }
}
