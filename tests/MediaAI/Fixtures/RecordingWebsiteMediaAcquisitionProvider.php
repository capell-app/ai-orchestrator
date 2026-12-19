<?php

declare(strict_types=1);

namespace Capell\MediaAI\Tests\Fixtures;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Data\WebsiteMediaProviderResponseData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;

final class RecordingWebsiteMediaAcquisitionProvider implements WebsiteMediaAcquisitionProvider
{
    public int $calls = 0;

    public function __construct(
        private readonly bool $isAvailable,
        private readonly WebsiteMediaProviderResponseData $response,
    ) {}

    public function available(): bool
    {
        return $this->isAvailable;
    }

    public function acquire(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, DateTimeImmutable $now): WebsiteMediaProviderResponseData
    {
        $this->calls++;

        return $this->response;
    }
}
