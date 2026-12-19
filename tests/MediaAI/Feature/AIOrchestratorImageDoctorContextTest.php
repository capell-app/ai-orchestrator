<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\RunAIOrchestratorCapabilityAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Support\AIOrchestratorImageDoctor;
use Illuminate\Support\Facades\Storage;

/** @return array<string, mixed> */
function buildImageDoctorContext(Media $media): array
{
    $provider = new class
    {
        public ?AIOrchestratorRunData $request = null;

        public function handle(AIOrchestratorRunData $request): ImageDoctorResult
        {
            $this->request = $request;

            return ImageDoctorResult::success('Image inspected.');
        }
    };
    app()->instance(RunAIOrchestratorCapabilityAction::class, $provider);

    $result = (new AIOrchestratorImageDoctor)->doctor($media, new ImageDoctorRequest(
        operation: 'improve',
        instructions: 'Tidy up the image.',
    ));

    expect($result->successful)->toBeTrue();
    throw_unless($provider->request instanceof AIOrchestratorRunData, RuntimeException::class, 'Expected an orchestrator request.');

    return $provider->request->context;
}

function mapImageDoctorResult(mixed $payload): ImageDoctorResult
{
    $provider = new readonly class($payload)
    {
        public function __construct(private mixed $payload) {}

        public function handle(AIOrchestratorRunData $request): mixed
        {
            return $this->payload;
        }
    };
    app()->instance(RunAIOrchestratorCapabilityAction::class, $provider);
    Storage::fake('public');
    $media = Media::factory()->model(Page::factory()->create())->create(['disk' => 'public']);

    return (new AIOrchestratorImageDoctor)->doctor($media, new ImageDoctorRequest(
        operation: 'improve',
        instructions: 'Tidy up the image.',
    ));
}

it('never sends raw storage disk or path for any media', function (): void {
    Storage::fake('public');

    $media = Media::factory()->model(Page::factory()->create())->create(['disk' => 'public']);

    $context = buildImageDoctorContext($media);

    expect($context['media'])
        ->not->toHaveKey('disk')
        ->not->toHaveKey('path')
        ->not->toHaveKey('file_name')
        ->not->toHaveKey('name')
        ->not->toHaveKey('model_type')
        ->not->toHaveKey('model_id')
        ->toHaveKey('url');
});

it('hands a short-lived temporary url and no permanent public url for private media', function (): void {
    Storage::fake('private', ['visibility' => 'private']);

    $media = Media::factory()->model(Page::factory()->create())->create(['disk' => 'private', 'conversions_disk' => 'private']);

    Storage::disk('private')->put($media->getPathRelativeToRoot(), 'binary-image-bytes');

    $context = buildImageDoctorContext($media);
    $mediaContext = $context['media'] ?? null;

    throw_unless(is_array($mediaContext), RuntimeException::class, 'Expected media context array.');

    $url = $mediaContext['url'] ?? null;
    $permanentUrl = $media->getFullUrl();

    // Either a temporary/signed URL is issued, or the URL is omitted entirely.
    // In no case may the permanent public URL be handed to the orchestrator.
    if (is_string($url) && $url !== '') {
        expect($url)->not->toBe($permanentUrl);
    } else {
        expect($url)->toBeNull();
    }
});

it('sends a normal full url for public media', function (): void {
    Storage::fake('public');
    config()->set('filesystems.disks.public.visibility', 'public');

    $media = Media::factory()->model(Page::factory()->create())->create(['disk' => 'public', 'conversions_disk' => 'public']);

    $context = buildImageDoctorContext($media);
    $mediaContext = $context['media'] ?? null;

    throw_unless(is_array($mediaContext), RuntimeException::class, 'Expected media context array.');

    expect($mediaContext['url'] ?? null)->toBe($media->getFullUrl());
});

it('maps ai orchestrator image output fields onto the image doctor result', function (): void {
    $result = mapImageDoctorResult([
        'successful' => true,
        'message' => 'Edited image generated.',
        'alt_text' => 'A cleaned product photo.',
        'caption' => 'Edited by Media AI.',
        'image_base64' => base64_encode('edited-image-bytes'),
        'image_mime_type' => 'image/png',
        'image_file_name' => 'edited-product.png',
    ]);

    expect($result->successful)->toBeTrue()
        ->and($result->message)->toBe('Edited image generated.')
        ->and($result->altText)->toBe('A cleaned product photo.')
        ->and($result->caption)->toBe('Edited by Media AI.')
        ->and($result->imageBase64)->toBe(base64_encode('edited-image-bytes'))
        ->and($result->imageMimeType)->toBe('image/png')
        ->and($result->imageFileName)->toBe('edited-product.png');
});
