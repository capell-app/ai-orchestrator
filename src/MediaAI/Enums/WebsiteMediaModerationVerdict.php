<?php

declare(strict_types=1);

namespace Capell\MediaAI\Enums;

enum WebsiteMediaModerationVerdict: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
}
