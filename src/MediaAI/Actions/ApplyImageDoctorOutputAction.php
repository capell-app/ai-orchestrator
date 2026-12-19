<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Translation;
use Capell\MediaAI\Data\ImageDoctorAppliedOutputData;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Support\ImageDoctorEditCollection;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use Throwable;

final class ApplyImageDoctorOutputAction
{
    use AsFake;
    use AsObject;

    public function handle(ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ImageDoctorResult $result): ?ImageDoctorAppliedOutputData
    {
        return DB::transaction(function () use ($context, $request, $result): ?ImageDoctorAppliedOutputData {
            $created = null;

            try {
                return $this->apply($context, $request, $result, $created);
            } catch (Throwable $throwable) {
                // The edited file may already be on the disk and the rollback only reverts its row,
                // so remove the file here or it is orphaned. A failed cleanup must not hide the cause.
                $this->discard(static fn (): ?Media => $created);

                throw $throwable;
            }
        });
    }

    /** @param  Closure(): ?Media  $resolve */
    private function discard(Closure $resolve): void
    {
        try {
            $resolve()?->forceDelete();
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }

    private function apply(ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ImageDoctorResult $result, ?Media &$created): ?ImageDoctorAppliedOutputData
    {
        Media::query()->whereKey($context->mediaId)->lockForUpdate()->first();
        $media = ResolveAuthorizedImageDoctorMediaAction::run($context);
        $fields = $this->applyMetadata($media, $context, $request, $result);
        $imageCreated = $this->applyImage($media, $context, $request, $result, $created);
        if ($fields === [] && ! $imageCreated) {
            return null;
        }

        $target = $media;
        if ($imageCreated) {
            $target = $this->editedMedia($media, $request->applicationDigest($context));
            if (! $target instanceof Media) {
                return null;
            }
        }

        $targetId = $target->getKey();
        if (! is_int($targetId)) {
            throw new RuntimeException('Image doctor output requires an integer media identity.');
        }

        return new ImageDoctorAppliedOutputData($context->mediaId, $targetId, $fields, $request->operation);
    }

    /**
     * Fills empty alternative text and caption. Existing values are replaced only when
     * the request explicitly chose overwrite; every change is recorded so it can be
     * audited and restored.
     *
     * @return list<string>
     */
    private function applyMetadata(Media $media, ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ImageDoctorResult $result): array
    {
        $generated = [
            'alt' => $this->safeMetadataText($result->altText, 'max_alt_length', 500),
            'caption' => $this->safeMetadataText($result->caption, 'max_caption_length', 2000),
        ];

        if ($generated['alt'] === null && $generated['caption'] === null) {
            return [];
        }

        $language = $this->language($request->locale);

        if (! $language instanceof Language) {
            return [];
        }

        $translation = $media->translations()->firstOrNew([
            'language_id' => $language->getKey(),
        ]);

        if (! $translation instanceof Translation) {
            return [];
        }

        $meta = is_array($translation->meta) ? $translation->meta : [];
        $changes = [];

        foreach ($generated as $field => $value) {
            $current = is_string($meta[$field] ?? null) && trim($meta[$field]) !== '' ? $meta[$field] : null;

            if ($value === null || $value === $current || ($current !== null && ! $request->overwriteMetadata)) {
                continue;
            }

            $meta[$field] = $value;
            $changes[$field] = ['previous' => $current, 'applied' => $value];
        }

        if ($changes === []) {
            return [];
        }

        $translation->forceFill([
            'language_id' => $language->getKey(),
            'meta' => $meta,
        ])->save();

        RecordImageDoctorMetadataChangeAction::run(
            media: $media,
            actor: (new ResolveAuthorizedImageDoctorMediaAction)->actor($context),
            languageCode: (string) $language->code,
            changes: $changes,
            operation: $request->operation,
        );

        return array_keys($changes);
    }

    private function safeMetadataText(?string $value, string $limitKey, int $fallbackLimit): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value);

        if (! is_string($normalized)) {
            return null;
        }

        $normalized = preg_replace('/\s+/u', ' ', $normalized);

        if (! is_string($normalized)) {
            return null;
        }

        $normalized = trim($normalized);

        if ($normalized === '') {
            return null;
        }

        $configuredLimit = config('capell-media-ai.image_doctor.' . $limitKey, $fallbackLimit);
        $limit = is_numeric($configuredLimit) ? max(1, (int) $configuredLimit) : $fallbackLimit;

        return mb_substr($normalized, 0, $limit);
    }

    private function applyImage(Media $media, ImageDoctorExecutionContext $context, ImageDoctorRequest $request, ImageDoctorResult $result, ?Media &$created = null): bool
    {
        $contents = $this->imageContents($result);

        if ($contents === null) {
            return false;
        }

        $applicationDigest = $request->applicationDigest($context);

        if ($this->editedMedia($media, $applicationDigest) instanceof Media) {
            return true;
        }

        $model = $media->model;

        if (! $model instanceof Model || ! method_exists($model, 'addMediaFromString')) {
            return false;
        }

        try {
            $added = $model
                ->addMediaFromString($contents)
                ->usingName($this->imageName($media, $request))
                ->usingFileName($this->imageFileName($media, $request, $result))
                ->withCustomProperties([
                    'capell_media_ai' => [
                        'source_media_id' => $media->getKey(),
                        'source_collection' => $media->collection_name,
                        'operation' => $request->operation,
                        'locale' => $request->locale,
                        'source_digest' => $context->sourceDigest,
                        'application_digest' => $applicationDigest,
                        'generated_at' => now()->toISOString(),
                    ],
                ])
                // Never into a one-image slot: the media library would delete the original to make room.
                ->toMediaCollection(ImageDoctorEditCollection::for($media), $media->disk);
        } catch (Throwable $throwable) {
            // The file may be written before the failure; the row is still visible inside this transaction.
            $this->discard(fn (): ?Media => $this->editedMedia($media, $applicationDigest));

            throw $throwable;
        }

        $created = $added;

        return true;
    }

    private function editedMedia(Media $media, string $applicationDigest): ?Media
    {
        return Media::query()
            ->where('model_type', $media->model_type)
            ->where('model_id', $media->model_id)
            ->where('collection_name', ImageDoctorEditCollection::for($media))
            ->whereKeyNot($media->getKey())
            ->get()
            ->first(fn (Media $candidate): bool => $candidate->getCustomProperty('capell_media_ai.application_digest') === $applicationDigest);
    }

    private function imageContents(ImageDoctorResult $result): ?string
    {
        $contents = $result->imageContents;

        if ((! is_string($contents) || $contents === '') && is_string($result->imageBase64) && $result->imageBase64 !== '') {
            $base64 = str_contains($result->imageBase64, ',') ? Str::after($result->imageBase64, ',') : $result->imageBase64;
            $contents = base64_decode($base64, true);
        }

        $configuredMaxBytes = config('capell-media-ai.image_doctor.max_output_bytes', 10485760);
        $maxBytes = max(1, is_int($configuredMaxBytes) ? $configuredMaxBytes : 10485760);

        if (! is_string($contents) || $contents === '' || strlen($contents) > $maxBytes) {
            return null;
        }

        $imageInfo = @getimagesizefromstring($contents);
        $detectedMime = is_array($imageInfo) ? $imageInfo['mime'] : null;
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

        return is_string($detectedMime)
            && in_array($detectedMime, $allowedMimes, true)
            && $result->imageMimeType === $detectedMime
                ? $contents
                : null;
    }

    private function imageName(Media $media, ImageDoctorRequest $request): string
    {
        return trim(sprintf('%s %s', $media->name, str_replace('_', ' ', $request->operation)));
    }

    private function imageFileName(Media $media, ImageDoctorRequest $request, ImageDoctorResult $result): string
    {
        $fileName = $result->imageFileName;

        if (is_string($fileName) && $fileName !== '') {
            $safeBaseName = basename(str_replace('\\', '/', $fileName));
            $stem = Str::slug(pathinfo($safeBaseName, PATHINFO_FILENAME));
            $extension = strtolower(pathinfo($safeBaseName, PATHINFO_EXTENSION));

            $allowedExtensions = match ($result->imageMimeType) {
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png' => ['png'],
                'image/webp' => ['webp'],
                'image/gif' => ['gif'],
                default => [],
            };

            if ($stem !== '' && in_array($extension, $allowedExtensions, true)) {
                return $stem . '.' . $extension;
            }
        }

        $extension = match ($result->imageMimeType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => pathinfo($media->file_name, PATHINFO_EXTENSION) ?: 'png',
        };

        return Str::slug($media->name . '-' . $request->operation) . '.' . $extension;
    }

    private function language(?string $locale): ?Language
    {
        $code = $locale !== null && $locale !== '' ? $locale : app()->getLocale();

        return Language::query()
            ->where('code', $code)
            ->first()
            ?? Language::query()->default()->ordered()->first()
            ?? Language::query()->ordered()->first();
    }
}
