<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\Core\Models\Media;
use Capell\MediaAI\Contracts\ImageEditingProvider;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Data\ImageEditingRequestData;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Serves the Doctor image capability with the configured image editing provider.
 * The orchestrator has already authorised the run; this reads the source image with
 * a size cap and sends only the bounded request.
 *
 * @method static ImageDoctorResult run(AIOrchestratorRunData $run)
 */
final class RunImageEditingCapabilityAction
{
    use AsFake;
    use AsObject;

    public static function media(AIOrchestratorRunData $run): ?Media
    {
        $context = $run->context['media'] ?? null;
        $mediaId = is_array($context) ? ($context['id'] ?? null) : null;

        if (! is_int($mediaId) || $mediaId < 1) {
            return null;
        }

        $media = Media::query()->find($mediaId);

        return $media instanceof Media && $media->isImage() ? $media : null;
    }

    public function handle(AIOrchestratorRunData $run): ImageDoctorResult
    {
        $media = self::media($run);

        if (! $media instanceof Media) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.source_unavailable'));
        }

        try {
            $request = new ImageDoctorRequest(
                operation: $this->contextString($run, 'operation') ?? '',
                instructions: $this->contextString($run, 'instructions') ?? '',
                locale: $this->contextString($run, 'locale'),
                model: $this->contextString($run, 'model'),
                executionId: $this->contextString($run, 'execution_id'),
            );
        } catch (InvalidArgumentException) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.output_refused'));
        }

        $maxBytes = config('capell-media-ai.image_doctor.provider.max_request_bytes', 10_485_760);
        $maxBytes = is_int($maxBytes) ? max(1, $maxBytes) : 10_485_760;

        try {
            $disk = Storage::disk($media->disk);
            $path = $media->getPathRelativeToRoot();

            if ($disk->size($path) > $maxBytes) {
                return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.source_too_large'));
            }

            $contents = $disk->get($path);
        } catch (Throwable) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.source_unavailable'));
        }

        if (! is_string($contents) || $contents === '') {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.source_unavailable'));
        }

        return resolve(ImageEditingProvider::class)->edit(new ImageEditingRequestData(
            request: $request,
            imageContents: $contents,
            imageMimeType: (string) $media->mime_type,
        ));
    }

    private function contextString(AIOrchestratorRunData $run, string $key): ?string
    {
        $value = $run->context[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
