<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Tests\Fixtures;

use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;

/** One page is closed to strangers, as Access Gate would have it. */
final readonly class PageBehindAGate implements PublicPageReadEligibility
{
    public function __construct(private int $pageId) {}

    public function key(): string
    {
        return 'one-page-behind-a-gate';
    }

    public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
    {
        return (int) $candidate->pageableId !== $this->pageId;
    }

    public function arePubliclyReadable(array $candidates): array
    {
        return array_values(array_map($this->isPubliclyReadable(...), $candidates));
    }
}
