<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Data\WebsiteMediaProviderResponseData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;
use LogicException;

final class UnavailableWebsiteMediaAcquisitionProvider implements WebsiteMediaAcquisitionProvider
{
    public function available(): bool
    {
        return false;
    }

    public function acquire(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, DateTimeImmutable $now): WebsiteMediaProviderResponseData
    {
        throw new LogicException('No managed Website Media acquisition provider is configured.');
    }
}
