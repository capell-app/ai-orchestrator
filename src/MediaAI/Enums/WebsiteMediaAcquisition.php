<?php

declare(strict_types=1);

namespace Capell\MediaAI\Enums;

enum WebsiteMediaAcquisition: string
{
    case Generate = 'generate';
    case Select = 'select';
}
