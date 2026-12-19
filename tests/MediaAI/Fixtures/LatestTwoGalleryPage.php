<?php

declare(strict_types=1);

namespace Capell\MediaAI\Tests\Fixtures;

use Capell\Core\Models\Page;
use Override;

/**
 * A page with a gallery that keeps only its two newest images, so a test can cover a
 * size-limited collection that is not a single-file slot.
 */
final class LatestTwoGalleryPage extends Page
{
    public const string MORPH_ALIAS = 'media-ai-latest-two-gallery-page';

    protected $table = 'pages';

    #[Override]
    public function getMorphClass(): string
    {
        return self::MORPH_ALIAS;
    }

    #[Override]
    public function registerMediaCollections(): void
    {
        parent::registerMediaCollections();

        $this->addMediaCollection('gallery')->onlyKeepLatest(2);
    }
}
