<?php

declare(strict_types=1);

namespace Capell\MediaAI\Enums;

enum ImageDoctorExecutionOutcome: string
{
    case Queued = 'queued';
    case Reviewable = 'reviewable';
    case Applied = 'applied';
    case Refused = 'refused';
    case Failed = 'failed';

    public function shouldRetry(): bool
    {
        return $this === self::Failed;
    }
}
