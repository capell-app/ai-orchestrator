<?php

declare(strict_types=1);

namespace Capell\MediaAI\Contracts;

use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Data\ImageEditingRequestData;

/**
 * Sends one bounded image editing request to an external provider and returns its
 * untrusted output. Implementations never write media, metadata or files.
 */
interface ImageEditingProvider
{
    public function available(): bool;

    public function edit(ImageEditingRequestData $request): ImageDoctorResult;
}
