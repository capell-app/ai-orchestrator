<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Admin\Support\MediaScope;
use Capell\Core\Models\Media;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Exceptions\ImageDoctorSourceUnavailable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * @method static Media run(ImageDoctorExecutionContext $context)
 */
final class ResolveAuthorizedImageDoctorMediaAction
{
    use AsFake;
    use AsObject;

    public function handle(ImageDoctorExecutionContext $context): Media
    {
        $actor = $this->actor($context);
        $media = Media::query()->with('model')->find($context->mediaId);

        if (! $media instanceof Media || ! $media->isImage()) {
            throw new ImageDoctorSourceUnavailable('Image doctor source media no longer exists.');
        }

        $owner = $media->model;
        $capture = new CaptureImageDoctorExecutionContextAction;

        if (
            $media->uuid !== $context->mediaUuid
            || $media->model_type !== $context->ownerType
            || ! $owner instanceof Model
            || $owner->getKey() !== $context->ownerKey
            || $capture->siteKey($owner) !== $context->siteKey
            || ! hash_equals($context->sourceDigest, $capture->sourceDigest($media))
        ) {
            throw new RuntimeException('Image doctor source media changed after dispatch.');
        }

        if (! MediaScope::actorCanUseMedia($actor, $media) || ! Gate::forUser($actor)->allows('update', $media)) {
            throw new RuntimeException('Image doctor actor is no longer authorized for this media.');
        }

        return $media;
    }

    public function actor(ImageDoctorExecutionContext $context): Authenticatable&Model
    {
        if (! is_subclass_of($context->actorClass, Model::class)) {
            throw new RuntimeException('Image doctor actor type is invalid.');
        }

        $actor = $context->actorClass::query()->find($context->actorKey);

        if (! $actor instanceof Model || ! $actor instanceof Authenticatable) {
            throw new RuntimeException('Image doctor actor no longer exists.');
        }

        return $actor;
    }
}
