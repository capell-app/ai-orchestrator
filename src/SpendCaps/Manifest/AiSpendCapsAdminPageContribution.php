<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Manifest;

use Capell\Core\Contracts\Extensions\ExtensionContribution;

final class AiSpendCapsAdminPageContribution implements ExtensionContribution
{
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }
}
