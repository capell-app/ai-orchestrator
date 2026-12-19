<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\MediaAI\Contracts\ImageEditingProvider;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Data\ImageEditingRequestData;

final class UnavailableImageEditingProvider implements ImageEditingProvider
{
    public function available(): bool
    {
        return false;
    }

    public function edit(ImageEditingRequestData $request): ImageDoctorResult
    {
        return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.not_configured'));
    }
}
