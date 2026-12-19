<?php

declare(strict_types=1);

namespace Capell\MediaAI\Contracts;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\MediaAI\Data\WebsiteMediaProviderResponseData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;

interface WebsiteMediaAcquisitionProvider
{
    public function available(): bool;

    public function acquire(
        WebsiteMediaRequestData $request,
        ProviderCallAuthorizationData $authorization,
        DateTimeImmutable $now,
    ): WebsiteMediaProviderResponseData;
}
