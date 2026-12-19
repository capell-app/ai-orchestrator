<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Page;
use Capell\MediaAI\Actions\ApplyImageDoctorMetadataAction;
use Capell\MediaAI\Actions\CaptureImageDoctorExecutionContextAction;
use Capell\MediaAI\Data\ImageDoctorExecutionContext;
use Capell\MediaAI\Data\ImageDoctorRequest;
use Capell\MediaAI\Data\ImageDoctorResult;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;

function applyImageDoctorContext(CapellMedia $media): ImageDoctorExecutionContext
{
    $actor = new class extends Authenticatable
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'users';

        public function isGlobalAdmin(): bool
        {
            return true;
        }

        public function hasRole(string $role): bool
        {
            return true;
        }

        /** @return Collection<int, int> */
        public function getAssignedSiteIds(): Collection
        {
            return collect();
        }
    };

    Relation::morphMap(['test-media-ai-apply-admin' => $actor::class], merge: true);

    $actor->forceFill([
        'name' => 'Media AI Apply Admin',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ])->save();

    return CaptureImageDoctorExecutionContextAction::run($media, $actor);
}

it('writes generated alt text and captions to localized media metadata', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $language = Language::query()->create([
        'name' => 'English',
        'code' => 'en',
        'default' => true,
        'status' => true,
    ]);

    $media = Page::factory()
        ->create()
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');

    $updated = ApplyImageDoctorMetadataAction::run(
        applyImageDoctorContext($media),
        new ImageDoctorRequest(
            operation: 'improve',
            instructions: 'Generate metadata.',
            locale: 'en',
        ),
        new ImageDoctorResult(
            successful: true,
            message: 'Metadata generated.',
            altText: 'A product image on a clean background.',
            caption: 'Product photography prepared for the catalogue.',
        ),
    );

    $translation = $media->translations()->where('language_id', $language->getKey())->first();

    expect($updated)->toBeTrue()
        ->and($translation?->meta['alt'])->toBe('A product image on a clean background.')
        ->and($translation?->meta['caption'])->toBe('Product photography prepared for the catalogue.');
});

it('creates an edited media item when the image doctor returns image output', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $page = Page::factory()->create();
    $media = $page
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');

    $updated = ApplyImageDoctorMetadataAction::run(
        applyImageDoctorContext($media),
        new ImageDoctorRequest(
            operation: 'remove_background',
            instructions: 'Remove the background.',
            locale: 'en',
        ),
        new ImageDoctorResult(
            successful: true,
            message: 'Background removed.',
            imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            imageMimeType: 'image/png',
            imageFileName: 'doctor-output.png',
        ),
    );

    $editedMedia = $page->media()
        ->whereKeyNot($media->getKey())
        ->first();

    expect($updated)->toBeTrue()
        ->and($editedMedia)->toBeInstanceOf(CapellMedia::class)
        ->and($editedMedia?->collection_name)->toBe('default')
        ->and($editedMedia?->disk)->toBe('public')
        ->and($editedMedia?->file_name)->toBe('doctor-output.png')
        ->and($editedMedia?->getCustomProperty('capell_media_ai.source_media_id'))->toBe($media->getKey())
        ->and($editedMedia?->getCustomProperty('capell_media_ai.operation'))->toBe('remove_background');

    Storage::disk('public')->assertExists($editedMedia->getPathRelativeToRoot());
});

it('revalidates the source immediately before applying provider output', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $media = Page::factory()
        ->create()
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');
    $context = applyImageDoctorContext($media);
    Storage::disk('public')->put($media->getPathRelativeToRoot(), 'replaced while provider was running');

    expect(fn (): mixed => ApplyImageDoctorMetadataAction::run(
        $context,
        new ImageDoctorRequest('improve', 'Generate metadata.', 'en'),
        ImageDoctorResult::success('Complete.'),
    ))->toThrow(RuntimeException::class, 'source media changed');
});

it('does not create duplicate edited media when a job is retried', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $page = Page::factory()->create();
    $media = $page
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');
    $context = applyImageDoctorContext($media);
    $request = new ImageDoctorRequest('remove_background', 'Remove the background.', 'en');
    $result = new ImageDoctorResult(
        successful: true,
        imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        imageMimeType: 'image/png',
        imageFileName: 'doctor-output.png',
    );

    ApplyImageDoctorMetadataAction::run($context, $request, $result);
    ApplyImageDoctorMetadataAction::run($context, $request, $result);

    $derivedMedia = $page->media()->whereKeyNot($media->getKey())->sole();

    expect($page->media()->whereKeyNot($media->getKey())->count())->toBe(1)
        ->and($derivedMedia->getCustomProperty('capell_media_ai.application_digest'))
        ->toBe($request->applicationDigest($context));
});

it('normalizes control characters and bounds provider metadata before persistence', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
    config()->set('capell-media-ai.image_doctor.max_alt_length', 8);
    config()->set('capell-media-ai.image_doctor.max_caption_length', 12);

    $language = Language::query()->create([
        'name' => 'English',
        'code' => 'en',
        'default' => true,
        'status' => true,
    ]);
    $media = Page::factory()
        ->create()
        ->addMedia(UploadedFile::fake()->image('hostile.jpg', 32, 32))
        ->toMediaCollection('default', 'public');

    $updated = ApplyImageDoctorMetadataAction::run(
        applyImageDoctorContext($media),
        new ImageDoctorRequest(operation: 'improve', instructions: 'Generate metadata.', locale: 'en'),
        new ImageDoctorResult(
            successful: true,
            altText: "  Safe\0 alt\ttext with an excessive suffix  ",
            caption: "Caption\u{202E}\nwith controls and an excessive suffix",
        ),
    );

    $meta = $media->translations()->where('language_id', $language->getKey())->first()?->meta;

    expect($updated)->toBeTrue()
        ->and($meta['alt'] ?? null)->toBe('Safe alt')
        ->and($meta['caption'] ?? null)->toBe('Caption with');
});

it('rejects metadata that is empty after sanitization or invalid utf-8', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    Language::query()->create([
        'name' => 'English',
        'code' => 'en',
        'default' => true,
        'status' => true,
    ]);
    $media = Page::factory()
        ->create()
        ->addMedia(UploadedFile::fake()->image('invalid.jpg', 32, 32))
        ->toMediaCollection('default', 'public');

    $updated = ApplyImageDoctorMetadataAction::run(
        applyImageDoctorContext($media),
        new ImageDoctorRequest(operation: 'improve', instructions: 'Generate metadata.', locale: 'en'),
        new ImageDoctorResult(
            successful: true,
            altText: "\0\x1B\u{200F}",
            caption: "\xC3\x28",
        ),
    );

    expect($updated)->toBeFalse()
        ->and($media->translations()->exists())->toBeFalse();
});

it('removes the written edited file when applying fails after the file write', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $page = Page::factory()->create();
    $media = $page
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');
    $context = applyImageDoctorContext($media);
    $filesBefore = Storage::disk('public')->allFiles();

    // Retrieving the freshly written edit row is the first step after the file write; fail there.
    CapellMedia::retrieved(static function (CapellMedia $retrieved) use ($media): void {
        if ($retrieved->getKey() !== $media->getKey()) {
            throw new RuntimeException('force failure after write');
        }
    });

    try {
        (function () use ($context): void {
            ApplyImageDoctorMetadataAction::run(
                $context,
                new ImageDoctorRequest('remove_background', 'Remove the background.', 'en'),
                new ImageDoctorResult(
                    successful: true,
                    imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
                    imageMimeType: 'image/png',
                    imageFileName: 'doctor-output.png',
                ),
            );
        })();
    } catch (RuntimeException) {
        // expected
    }

    expect($page->media()->count())->toBe(1)
        ->and(Storage::disk('public')->allFiles())->toEqualCanonicalizing($filesBefore);
});

it('removes the written file when media-library fails after copying it', function (): void {
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $page = Page::factory()->create();
    $media = $page
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');
    $context = applyImageDoctorContext($media);
    $filesBefore = Storage::disk('public')->allFiles();

    // Fires from inside toMediaCollection, after the file has been written.
    Event::listen(MediaHasBeenAddedEvent::class, static function (): never {
        throw new RuntimeException('failure inside toMediaCollection');
    });

    expect(fn (): mixed => ApplyImageDoctorMetadataAction::run(
        $context,
        new ImageDoctorRequest('remove_background', 'Remove the background.', 'en'),
        new ImageDoctorResult(
            successful: true,
            imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            imageMimeType: 'image/png',
            imageFileName: 'doctor-output.png',
        ),
    ))->toThrow(RuntimeException::class, 'failure inside toMediaCollection');

    expect(Storage::disk('public')->allFiles())->toEqualCanonicalizing($filesBefore);
});

it('reports a failed cleanup instead of hiding the original failure', function (): void {
    Storage::fake('public');
    Exceptions::fake();
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);

    $page = Page::factory()->create();
    $media = $page
        ->addMedia(UploadedFile::fake()->image('doctor.jpg', 120, 80))
        ->toMediaCollection('default', 'public');
    $context = applyImageDoctorContext($media);

    Event::listen(MediaHasBeenAddedEvent::class, static function (): never {
        throw new RuntimeException('original failure');
    });
    CapellMedia::deleting(static function (): never {
        throw new LogicException('cleanup failure');
    });

    expect(fn (): mixed => ApplyImageDoctorMetadataAction::run(
        $context,
        new ImageDoctorRequest('remove_background', 'Remove the background.', 'en'),
        new ImageDoctorResult(
            successful: true,
            imageBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            imageMimeType: 'image/png',
            imageFileName: 'doctor-output.png',
        ),
    ))->toThrow(RuntimeException::class, 'original failure');

    Exceptions::assertReported(static fn (LogicException $exception): bool => $exception->getMessage() === 'cleanup failure');
});
