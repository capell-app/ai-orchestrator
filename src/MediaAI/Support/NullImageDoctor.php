<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\Core\Models\Media;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;

final class NullImageDoctor implements ImageDoctor
{
    public function __construct(
        private readonly ?string $diagnostic = null,
    ) {}

    public function doctor(Media $media, ImageDoctorRequest $request): ImageDoctorResult
    {
        return ImageDoctorResult::failure($this->diagnostic ?? (string) __('capell-ai-orchestrator::media-ai.not_configured'));
    }

    public function diagnostic(): string
    {
        return $this->diagnostic ?? (string) __('capell-ai-orchestrator::media-ai.not_configured');
    }
}
