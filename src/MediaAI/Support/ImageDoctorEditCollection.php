<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\Core\Models\Media;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;

/**
 * Chooses where an edited image is saved so the original always survives.
 *
 * A collection with a size limit (a one-image slot such as a page's main image or a
 * site logo) keeps only its newest items, so adding the edit there would delete the
 * original. Those edits go to a separate collection on the same owner instead, and the
 * slot keeps the original until an editor replaces it. Unlimited collections, such as
 * ordinary library uploads, receive the edit beside the original.
 */
final class ImageDoctorEditCollection
{
    public const string NAME = 'capell-media-ai-edits';

    public static function for(Media $source): string
    {
        $owner = $source->model;

        if (! $owner instanceof Model || ! method_exists($owner, 'getMediaCollection')) {
            return self::NAME;
        }

        $collection = $owner->getMediaCollection($source->collection_name);

        if (! $collection instanceof MediaCollection) {
            return $source->collection_name;
        }

        return $collection->singleFile || $collection->collectionSizeLimit !== false
            ? self::NAME
            : $source->collection_name;
    }
}
