<?php

declare(strict_types=1);

namespace Capell\MediaAI\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;

final class MediaAIBatchCommandContribution implements ExtensionContribution
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
