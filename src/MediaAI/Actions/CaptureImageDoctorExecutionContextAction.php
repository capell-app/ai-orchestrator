<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static ImageDoctorExecutionContext run(Media $media, Authenticatable&Model $actor)
 */
final class CaptureImageDoctorExecutionContextAction
{
    use AsFake;
    use AsObject;

    public function handle(Media $media, Authenticatable&Model $actor): ImageDoctorExecutionContext
    {
        $media->loadMissing('model');

        $mediaId = $this->integerKey($media);
        $mediaUuid = $this->stringAttribute($media, 'uuid');
        $owner = $media->model;

        if ($mediaId < 1 || $mediaUuid === '' || ! $owner instanceof Model) {
            throw new RuntimeException('Image doctor media does not have a stable identity.');
        }

        $ownerKey = $this->modelKey($owner);
        $actorKey = $this->modelKey($actor);

        return new ImageDoctorExecutionContext(
            mediaId: $mediaId,
            mediaUuid: $mediaUuid,
            ownerType: $media->model_type,
            ownerKey: $ownerKey,
            siteKey: $this->siteKey($owner),
            sourceDigest: $this->sourceDigest($media),
            actorClass: $actor::class,
            actorKey: $actorKey,
        );
    }

    public function sourceDigest(Media $media): string
    {
        $stream = Storage::disk($media->disk)->readStream($media->getPathRelativeToRoot());

        if (! is_resource($stream)) {
            throw new RuntimeException('Image doctor source media could not be read.');
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    public function siteKey(Model $owner): int|string|null
    {
        if ($owner instanceof Site) {
            return $this->modelKey($owner);
        }

        if ($owner instanceof Pageable) {
            $site = $owner->site()->first();

            return $site instanceof Site ? $this->modelKey($site) : null;
        }

        if ($owner instanceof Layout) {
            return is_int($owner->site_id) || is_string($owner->site_id) ? $owner->site_id : null;
        }

        if ($owner instanceof Translation) {
            $owner->loadMissing('translatable');

            return $owner->translatable instanceof Model ? $this->siteKey($owner->translatable) : null;
        }

        return null;
    }

    private function integerKey(Model $model): int
    {
        $key = $model->getKey();

        return is_int($key) ? $key : (is_string($key) && ctype_digit($key) ? (int) $key : 0);
    }

    private function modelKey(Model $model): int|string
    {
        $key = $model->getKey();

        if (! is_int($key) && ! is_string($key)) {
            throw new RuntimeException('Image doctor context model does not have a stable key.');
        }

        return $key;
    }

    private function stringAttribute(Model $model, string $attribute): string
    {
        $value = $model->getAttribute($attribute);

        return is_string($value) ? $value : '';
    }
}
