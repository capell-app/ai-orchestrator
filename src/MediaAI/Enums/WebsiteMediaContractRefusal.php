<?php

declare(strict_types=1);

namespace Capell\MediaAI\Enums;

enum WebsiteMediaContractRefusal: string
{
    case None = 'none';
    case ProviderUnavailable = 'provider_unavailable';
    case ReleaseAuthorityUnavailable = 'release_authority_unavailable';
    case InvalidExecution = 'invalid_execution';
    case IdentityMismatch = 'identity_mismatch';
    case InvalidAssetEvidence = 'invalid_asset_evidence';
}
